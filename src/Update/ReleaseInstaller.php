<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Backups\Restore\BackupRestorer;
use Croon\Config\UpdateMode;
use Croon\Database\Migrator;
use Croon\Install\Requirement;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\OperationConflict;
use Croon\Support\Clock;
use Croon\Support\LongRequest;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Installs a release as a job (`updates.start` or `updates.upload`), batch
 * by batch, so each request fits shared hosting's time limits:
 *
 * 1. `download`: the archive, in ranges of `CHUNK_BYTES`, resuming where
 *    the last batch stopped (an uploaded archive skips it);
 * 2. `verify`: its size and SHA-256 against the signed manifest;
 * 3. `extract`: its files into `storage/update/staging/`, each checked
 *    against the manifest; the job then waits, `checked`, for someone to
 *    confirm (`updates.confirm`), ideally after a backup;
 * 4. `swap`: in one request, the code is replaced in maintenance mode
 *    (`CodeSwap`), undone if anything fails;
 * 5. `migrate`: the next batch, already run by the new code, makes sure
 *    the database migrations ran, leaves maintenance mode, and removes
 *    the work files.
 *
 * Every batch verifies the manifest again, so nothing written to
 * `storage/update/` between batches can change what is installed. Errors
 * that trying again can fix (a lost connection, a full disk) stay on the
 * job; a release that does not match its signature ends it `failed`.
 *
 * The job's data and stages are a contract between consecutive versions:
 * the `migrate` stage runs in the version being installed.
 *
 * While Pro is loaded, a release that does not offer the contract Pro was
 * made for (`$proContract`) leaves it unloaded until the Pro for the new one
 * is installed. Such a release is installed only when the kept key offers
 * that Pro and whoever updates accepts it; otherwise it is refused and the
 * installation stays on its major.
 */
final readonly class ReleaseInstaller
{
    public const string KIND = 'updates.install';

    public const string SUBJECT = 'updates';

    /** Bytes each download request asks for. */
    public const int CHUNK_BYTES = 4_194_304;

    /** Errors after which trying again cannot help: the job ends. */
    private const array FATAL = ['archive_mismatch', 'manifest_invalid', 'signature_invalid', 'no_release_key', 'version_mismatch', 'not_newer', 'rollback_failed'];

    private const string MANIFEST = 'work/manifest.json';

    private const string ARCHIVE = 'work/release.zip';

    public function __construct(
        private string $version,
        private HttpClient $http,
        private ReleaseSignature $signature,
        private UpdateStore $store,
        private CodeSwap $swap,
        private Maintenance $maintenance,
        private UpdateRequirements $requirements,
        private JobRepository $jobs,
        private Migrator $migrator,
        private string $migrateLock,
        private Clock $clock,
        private LoggerInterface $logger,
        private ProChecker $pro,
        private int $chunkBytes = self::CHUNK_BYTES,
        private ?int $proContract = null,
        private UpdateMode $mode = UpdateMode::Builtin,
    ) {}

    /**
     * Starts installing the release the last check found.
     *
     * @param  bool  $acceptPro  whether leaving the loaded Pro unloaded until its next release is installed was accepted
     *
     * @throws OperationConflict `updates_by_deployment`, `no_update`, `not_newer`, `pro_needs_update` (with the Pro offered, `pro`), `pro_unsupported` (with `why`), `requirements`, `restore_running`, or `update_running`
     */
    public function startFromCheck(?UpdateCheck $check, string $actorId, bool $acceptPro = false): Job
    {
        $this->requireUpdatable();

        if ($check?->manifest === null || $check->release === null || $check->envelope === null) {
            throw new OperationConflict('no_update');
        }

        return $this->start($check->manifest, $check->envelope, ['source' => 'feed', 'archiveUrl' => $check->release->archiveUrl], $actorId, null, $acceptPro);
    }

    /**
     * Starts installing an uploaded archive with its signed manifest.
     *
     * @throws OperationConflict like `startFromCheck()`, or with the reason the manifest does not verify
     */
    public function startFromUpload(string $archive, string $envelope, string $actorId, bool $acceptPro = false): Job
    {
        $this->requireUpdatable();

        try {
            $manifest = $this->signature->verify($envelope);
        } catch (UpdateFailed $exception) {
            throw new OperationConflict($exception->reason);
        }

        return $this->start($manifest, $envelope, ['source' => 'upload'], $actorId, $archive, $acceptPro);
    }

    /**
     * Runs one batch within `$limits`.
     */
    public function run(Job $job, BatchLimits $limits): Job
    {
        try {
            $manifest = $this->signature->verify(is_file($this->store->path(self::MANIFEST)) ? (string) file_get_contents($this->store->path(self::MANIFEST)) : '');

            // Another release signed by the same key, put in its place, is refused.
            if ($manifest->version !== ($job->input['version'] ?? null)) {
                throw new UpdateFailed('version_mismatch', 'The stored manifest is not the release this update installs.');
            }

            return match ($job->data['stage'] ?? null) {
                'download' => $this->download($job, $manifest, $limits),
                'verify', 'extract' => $this->extract($job, $manifest, $limits),
                'swap' => $this->replaceCode($job, $manifest),
                'migrate' => $this->finish($job, $manifest),
                default => $job->withState(JobState::Failed)->withError('unexpected'),
            };
        } catch (UpdateFailed $exception) {
            return in_array($exception->reason, self::FATAL, true) ? $this->fail($job, $exception->reason) : $job->withError($exception->reason);
        } catch (Throwable $exception) {
            $this->logger->error('An update batch failed: ' . $exception->getMessage(), ['exception' => $exception]);

            return $job->withError('unexpected');
        }
    }

    /**
     * The job once confirmed: the next batch replaces the code.
     */
    public function confirm(Job $job): Job
    {
        return $job->withState(JobState::Converting)
            ->advanced('0', 0, 1, ['stage' => 'swap'] + $job->report, ['stage' => 'swap'] + $job->data);
    }

    /**
     * Removes what an update that has not replaced the code left behind.
     */
    public function discard(): void
    {
        $this->store->clearWork();
    }

    /**
     * Refuses an update where config.php leaves updates to the deployment,
     * which would put the old code back on its next run.
     *
     * @throws OperationConflict `updates_by_deployment`
     */
    public function requireUpdatable(): void
    {
        if ($this->mode === UpdateMode::Deployment) {
            throw new OperationConflict('updates_by_deployment');
        }
    }

    /**
     * Refuses a release the loaded Pro was not made for unless the key
     * offers the Pro for it, asked now, and it was accepted.
     *
     * @throws OperationConflict `pro_unsupported` or `pro_needs_update`
     */
    private function requirePro(ReleaseManifest $manifest, bool $accepted): void
    {
        if ($this->proContract === null || $manifest->contract === $this->proContract) {
            return;
        }

        $offer = $this->pro->offer($manifest->contract, $this->clock->now());

        if ($offer->version === null) {
            throw new OperationConflict('pro_unsupported', ['version' => $manifest->version, 'contract' => $manifest->contract, 'why' => $offer->error]);
        }

        if (! $accepted) {
            throw new OperationConflict('pro_needs_update', ['version' => $manifest->version, 'contract' => $manifest->contract, 'pro' => $offer->version]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws OperationConflict
     */
    private function start(ReleaseManifest $manifest, string $envelope, array $input, string $actorId, ?string $archive, bool $acceptPro): Job
    {
        if (! $manifest->isNewerThan($this->version)) {
            throw new OperationConflict('not_newer', ['version' => $manifest->version]);
        }

        $this->requirePro($manifest, $acceptPro);

        $failed = array_values(array_filter(
            $this->requirements->forRelease($manifest),
            static fn(Requirement $requirement): bool => $requirement->required && ! $requirement->passed,
        ));

        if ($failed !== []) {
            throw new OperationConflict('requirements', ['requirements' => array_map(static fn(Requirement $requirement): string => $requirement->id, $failed)]);
        }

        // It would replace the jobs and the database this works with.
        if ($this->jobs->inStates(JobState::active(), subject: BackupRestorer::SUBJECT) !== []) {
            throw new OperationConflict('restore_running');
        }

        $stage = $archive === null ? 'download' : 'verify';
        $job = $this->jobs->create(
            self::KIND,
            self::SUBJECT,
            JobState::Checking,
            ['version' => $manifest->version] + $input,
            $archive === null ? $manifest->archiveBytes : 0,
            $actorId,
            ['stage' => $stage, 'from' => $this->version, 'release' => $manifest->summary()],
        ) ?? throw new OperationConflict('update_running');

        $this->store->clearWork();
        $this->store->write(self::MANIFEST, $envelope);

        if ($archive !== null && ! @rename($archive, $this->store->path(self::ARCHIVE))) {
            throw new UpdateFailed('write_failed', 'Could not keep the uploaded archive.');
        }

        return $this->jobs->save($job->advanced('0', 0, $job->total, $job->report, ['stage' => $stage, 'bytes' => 0] + $input));
    }

    /**
     * Downloads ranges of the archive within `$limits` (`RangedDownload`).
     *
     * @throws UpdateFailed
     */
    private function download(Job $job, ReleaseManifest $manifest, BatchLimits $limits): Job
    {
        $url = is_string($job->data['archiveUrl'] ?? null) ? $job->data['archiveUrl'] : throw new UpdateFailed('download_failed', 'The job has no archive address.');
        $bytes = is_int($job->data['bytes'] ?? null) ? max(0, $job->data['bytes']) : 0;
        $total = $manifest->archiveBytes;
        $bytes = (new RangedDownload($this->http, $this->chunkBytes))->advance($url, $this->store->path(self::ARCHIVE), $bytes, $total, $limits);
        $stage = $bytes >= $total ? 'verify' : 'download';

        return $job->advanced((string) $bytes, $bytes, $total, ['stage' => $stage] + $job->report, ['stage' => $stage, 'bytes' => $bytes] + $job->data);
    }

    /**
     * @throws UpdateFailed
     */
    private function extract(Job $job, ReleaseManifest $manifest, BatchLimits $limits): Job
    {
        $archive = new ReleaseArchive($this->store->path(self::ARCHIVE), $manifest);
        $staging = $this->store->path('staging');

        if (($job->data['stage'] ?? null) === 'verify') {
            $archive->verify();
            $this->store->delete('staging');
            $entries = $archive->entries();
            $job = $job->advanced('0', 0, $entries, ['stage' => 'extract'] + $job->report, ['stage' => 'extract', 'entries' => $entries] + $job->data);
        }

        $entries = is_int($job->data['entries'] ?? null) ? $job->data['entries'] : 0;
        $index = $archive->extract($staging, (int) $job->checkpoint, $limits);

        if ($index < $entries) {
            return $job->advanced((string) $index, $index, $entries, $job->report, $job->data);
        }

        $archive->verifyStaged($staging);
        $changes = $this->swap->plan($manifest)->summary();
        $ready = $job->advanced((string) $index, $index, $entries, ['stage' => 'ready', 'changes' => $changes] + $job->report, ['stage' => 'ready'] + $job->data);

        return $ready->withState(JobState::Checked);
    }

    /**
     * @throws UpdateFailed
     */
    private function replaceCode(Job $job, ReleaseManifest $manifest): Job
    {
        // A swap must not stop halfway: give it time, and let it finish if
        // the browser goes away.
        LongRequest::allow(300);

        try {
            // A swap a timeout stopped is undone before the version is
            // compared: this request may run the release's code, whose
            // version is the target. Once undone, the update is tried again.
            if ($this->swap->recover($this->clock->now())) {
                throw new UpdateFailed('swap_failed', 'An interrupted swap was undone.');
            }

            if ($this->mode === UpdateMode::Deployment) {
                throw new UpdateFailed('updates_by_deployment', 'This installation is updated by its deployment, not by the panel.');
            }

            // Unless its swap is done already (the batch that did it could not save).
            if (! $this->swap->isSwapped($job->id) && ! $manifest->isNewerThan($this->version)) {
                throw new UpdateFailed('not_newer', 'The release is not newer than the running version.');
            }

            $this->swap->swap($job->id, $manifest, $this->store->path('staging'), $this->version, $this->clock->now());
        } catch (UpdateFailed $exception) {
            if (in_array($exception->reason, self::FATAL, true)) {
                throw $exception;
            }

            $this->logger->warning('An update was undone: ' . $exception->getMessage(), ['exception' => $exception]);
            $ready = $job->advanced($job->checkpoint, 0, 1, ['stage' => 'ready'] + $job->report, ['stage' => 'ready'] + $job->data);

            return $ready->withState(JobState::Checked)->withError($exception->reason);
        }

        return $job->advanced('1', 1, 1, ['stage' => 'migrate'] + $job->report, ['stage' => 'migrate'] + $job->data);
    }

    /**
     * @throws UpdateFailed `old_code_running` while the server still runs the replaced code
     */
    private function finish(Job $job, ReleaseManifest $manifest): Job
    {
        if ($this->version !== $manifest->version) {
            throw new UpdateFailed('old_code_running', 'The server still runs the previous version.');
        }

        $this->migrator->migrateIfPending($this->migrateLock);
        $this->maintenance->leave();
        $this->store->clearWork();
        $done = $job->advanced('1', 1, 1, ['stage' => 'done'] + $job->report, ['stage' => 'done'] + $job->data);

        return $done->withState(JobState::Done);
    }

    private function fail(Job $job, string $reason): Job
    {
        $this->store->clearWork();

        return $job->withState(JobState::Failed)->withError($reason);
    }
}
