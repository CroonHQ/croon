<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Backups\Restore\BackupRestorer;
use Croon\Extension\ProLoader;
use Croon\Extension\ProRefused;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\OperationConflict;
use Croon\Paths;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Installs the Croon Pro release the license key offers (`pro.install`)
 * as a job, batch by batch, so each request fits shared hosting's time
 * limits:
 *
 * 1. `download`: the archive, in ranges, resuming where the last batch
 *    stopped (`RangedDownload`);
 * 2. `verify`: its size and SHA-256 against the signed release manifest;
 * 3. `extract`: its files into `storage/pro-update/staging/`, each checked
 *    against that manifest;
 * 4. `install`: the staged copy is checked as Croon loads Pro (its own
 *    signed manifest, this Croon's contract and version, every file), then
 *    takes the place of `pro/` with two renames; the Pro it replaces stays
 *    in `storage/pro-update/previous/` until the next install, and is put
 *    back if the second rename fails. A batch that dies between the
 *    renames leaves `pro/` missing until the next batch, which keeps
 *    `previous/` and tries again; one that dies after them is done.
 *
 * Pro has no data of its own to migrate and loads on every request, so no
 * maintenance mode is needed: the next request runs the new Pro. Every
 * batch verifies the manifest again. It shares the updater's subject, so
 * Croon and Pro are never installed at the same time (`update_running`).
 */
final readonly class ProInstaller
{
    public const string KIND = 'pro.install';

    /** Errors after which trying again cannot help: the job ends. */
    private const array FATAL = ['archive_mismatch', 'manifest_invalid', 'signature_invalid', 'no_release_key', 'version_mismatch', 'contract_mismatch', 'croon_too_old', 'file_missing', 'file_modified'];

    private const string MANIFEST = 'work/manifest.json';

    private const string ARCHIVE = 'work/pro.zip';

    private const string STAGING = 'staging';

    private const string PREVIOUS = 'previous';

    public function __construct(
        private HttpClient $http,
        private ReleaseSignature $signature,
        private UpdateStore $store,
        private ProLoader $loader,
        private Paths $paths,
        private JobRepository $jobs,
        private LoggerInterface $logger,
        private ?string $installed,
        private int $chunkBytes = ReleaseInstaller::CHUNK_BYTES,
    ) {}

    /**
     * Starts installing the release the last check found. A loaded Pro is
     * only ever replaced by a newer one; an absent or refused one by any.
     *
     * @param  bool  $loaded  whether the installed Pro (`$installed`) loads
     *
     * @throws OperationConflict `no_update`, `not_newer`, `requirements`, `restore_running`, or `update_running`
     */
    public function start(?ProCheck $check, bool $loaded, string $actorId): Job
    {
        $manifest = $check?->manifest;

        if ($check === null || $manifest === null || $check->release === null || $check->envelope === null) {
            throw new OperationConflict('no_update');
        }

        if ($loaded && $this->installed !== null && ! $manifest->isNewerThan($this->installed)) {
            throw new OperationConflict('not_newer', ['version' => $manifest->version]);
        }

        $failed = $this->failedRequirements();

        if ($failed !== []) {
            throw new OperationConflict('requirements', ['requirements' => $failed]);
        }

        // It would replace the jobs and the database this works with.
        if ($this->jobs->inStates(JobState::active(), subject: BackupRestorer::SUBJECT) !== []) {
            throw new OperationConflict('restore_running');
        }

        $job = $this->jobs->create(
            self::KIND,
            ReleaseInstaller::SUBJECT,
            JobState::Checking,
            ['version' => $manifest->version],
            $manifest->archiveBytes,
            $actorId,
            ['stage' => 'download', 'from' => $this->installed, 'release' => $manifest->summary()],
        ) ?? throw new OperationConflict('update_running');

        $this->discard();
        $this->store->write(self::MANIFEST, $check->envelope);

        return $this->jobs->save($job->advanced('0', 0, $job->total, $job->report, ['stage' => 'download', 'bytes' => 0, 'archiveUrl' => $check->release->archiveUrl]));
    }

    /**
     * Runs one batch within `$limits`.
     */
    public function run(Job $job, BatchLimits $limits): Job
    {
        try {
            $envelope = is_file($this->store->path(self::MANIFEST)) ? (string) file_get_contents($this->store->path(self::MANIFEST)) : '';
            $manifest = $this->signature->verify($envelope, ReleaseManifest::PRO_PRODUCT);

            if ($manifest->version !== ($job->input['version'] ?? null)) {
                throw new UpdateFailed('version_mismatch', 'The stored manifest is not the release this job installs.');
            }

            return match ($job->data['stage'] ?? null) {
                'download' => $this->download($job, $manifest, $limits),
                'verify', 'extract' => $this->extract($job, $manifest, $limits),
                'install' => $this->install($job),
                default => $job->withState(JobState::Failed)->withError('unexpected'),
            };
        } catch (UpdateFailed $exception) {
            return in_array($exception->reason, self::FATAL, true) ? $this->fail($job, $exception->reason) : $job->withError($exception->reason);
        } catch (ProRefused $refused) {
            return $this->fail($job, $refused->reason);
        } catch (Throwable $exception) {
            $this->logger->error('A Pro install batch failed: ' . $exception->getMessage(), ['exception' => $exception]);

            return $job->withError('unexpected');
        }
    }

    /**
     * Removes what an install that has not replaced `pro/` left behind.
     */
    public function discard(): void
    {
        $this->store->clearWork();
    }

    /**
     * What installing needs from the server: reading ZIP archives, and
     * writing the installation's root (for `pro/`) and storage.
     *
     * @return list<string> the ids of those that fail
     */
    public function failedRequirements(): array
    {
        $failed = [];

        if (! ReleaseArchive::supported()) {
            $failed[] = 'zip';
        }

        $pro = $this->paths->pro();

        if (! is_writable($this->paths->root) || (is_dir($pro) && ! is_writable($pro))) {
            $failed[] = 'writable';
        }

        if (! is_writable($this->paths->storage())) {
            $failed[] = 'storage';
        }

        return $failed;
    }

    /**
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
        $staging = $this->store->path(self::STAGING);

        if (($job->data['stage'] ?? null) === 'verify') {
            $archive->verify();
            $this->store->delete(self::STAGING);
            $entries = $archive->entries();
            $job = $job->advanced('0', 0, $entries, ['stage' => 'extract'] + $job->report, ['stage' => 'extract', 'entries' => $entries] + $job->data);
        }

        $entries = is_int($job->data['entries'] ?? null) ? $job->data['entries'] : 0;
        $index = $archive->extract($staging, (int) $job->checkpoint, $limits);

        if ($index < $entries) {
            return $job->advanced((string) $index, $index, $entries, $job->report, $job->data);
        }

        $archive->verifyStaged($staging);

        return $job->advanced((string) $index, $index, $entries, ['stage' => 'install'] + $job->report, ['stage' => 'install'] + $job->data);
    }

    /**
     * Checks the staged Pro as Croon loads it, then puts it in place of
     * `pro/`.
     *
     * @throws UpdateFailed `write_failed`
     * @throws ProRefused
     */
    private function install(Job $job): Job
    {
        $staging = $this->store->path(self::STAGING);
        $previous = $this->store->path(self::PREVIOUS);
        $pro = $this->paths->pro();

        // A batch that put the new Pro in place but did not save the job.
        if (! is_dir($staging) && $this->installedVersion() === ($job->input['version'] ?? null)) {
            return $this->done($job);
        }

        $this->loader->check($staging);

        // Without `pro/`, an earlier batch moved it aside: `previous/` is the only copy.
        if (is_dir($pro)) {
            $this->store->delete(self::PREVIOUS);

            if (! @rename($pro, $previous)) {
                throw new UpdateFailed('write_failed', 'Could not move the installed Pro aside.');
            }
        }

        if (! @rename($staging, $pro)) {
            if (is_dir($previous) && ! @rename($previous, $pro)) {
                $this->logger->error('Could not put the replaced Pro back from storage/pro-update/previous/.');
            }

            throw new UpdateFailed('write_failed', 'Could not put the new Pro in place.');
        }

        return $this->done($job);
    }

    private function done(Job $job): Job
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }

        $this->store->clearWork();

        return $job->advanced('1', 1, 1, ['stage' => 'done'] + $job->report, ['stage' => 'done'] + $job->data)->withState(JobState::Done);
    }

    /**
     * The version of the Pro in `pro/` as its manifest says, unverified,
     * or null without one.
     */
    private function installedVersion(): ?string
    {
        $envelope = json_decode((string) @file_get_contents($this->paths->pro('manifest.json')), true);
        $payload = is_array($envelope) && is_string($envelope['payload'] ?? null) ? json_decode($envelope['payload'], true) : null;

        return is_array($payload) && is_string($payload['version'] ?? null) ? $payload['version'] : null;
    }

    private function fail(Job $job, string $reason): Job
    {
        $this->discard();

        return $job->withState(JobState::Failed)->withError($reason);
    }
}
