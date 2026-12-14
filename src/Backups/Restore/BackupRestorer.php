<?php

declare(strict_types=1);

namespace Croon\Backups\Restore;

use Croon\Application;
use Croon\Backups\ArchivedFile;
use Croon\Backups\Backup;
use Croon\Backups\BackupBuilder;
use Croon\Backups\BackupFailed;
use Croon\Backups\BackupManifest;
use Croon\Backups\BackupReason;
use Croon\Backups\BackupSources;
use Croon\Backups\BackupStore;
use Croon\Backups\BackupVerifier;
use Croon\Backups\ZipReader;
use Croon\Config\Config;
use Croon\Config\DatabaseDriver;
use Croon\Database\Migration;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\OperationConflict;
use Croon\Operations\ResourceNotFound;
use Croon\Paths;
use Croon\Support\Clock;
use Croon\Support\LongRequest;
use Croon\Update\Maintenance;
use Croon\Update\ReleaseInstaller;
use Croon\Update\UpdateFailed;
use Croon\Update\UpdateStore;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Puts an installation back as a backup holds it, as a job
 * (`backups.restore`) run batch by batch:
 *
 * 1. `extract`: every file of the archive is written to `storage/restore/`
 *    and checked against the manifest. A damaged backup ends here.
 * 2. `database`: the backup's database is made ready beside the one in use
 *    (`RestoredDatabase`). Until here nothing changed, and people work on.
 * 3. `safety` and `check`: the installation as it is now is backed up, and
 *    that backup verified, to go back to. From here the panel is held
 *    back (`Maintenance::RESTORING`), so no change is missing from it;
 *    sites still read content.
 * 4. `swap`: in one request, everything in maintenance, the files and then
 *    the database are exchanged (`swap()`).
 *
 * The exchange is all or nothing. Its journal (`journal.json`) is written
 * before anything moves, and the database goes last and at once, so which
 * of the two databases is there tells what to do with one that stopped
 * halfway: the job being in it means it was not exchanged, and the files
 * go back; a backup never holds that job. The next request, whichever it
 * is, does so (`recover()`).
 *
 * Everyone is signed out: backups hold no sessions. `config.php` is never
 * touched, and the jobs of the installation as it was go with it.
 */
final readonly class BackupRestorer
{
    public const string KIND = 'backups.restore';

    /** Apart from backups: the one made in `safety` takes their turn. */
    public const string SUBJECT = 'restore';

    /** Written once everything is ready, and needed to exchange anything. */
    private const string READY = 'ready.json';

    private const string JOURNAL = 'journal.json';

    private const string LOCK = 'restore.lock';

    /** How many of the files in the way are named. */
    private const int FILES_TOLD = 20;

    private RestoredFiles $files;

    /**
     * @param  UpdateStore  $work  `storage/restore/`
     * @param  list<Migration>  $migrations
     */
    public function __construct(
        private Paths $paths,
        private Config $config,
        private JobRepository $jobs,
        private BackupStore $backups,
        private BackupBuilder $builder,
        private BackupVerifier $verifier,
        private Maintenance $maintenance,
        private UpdateStore $work,
        private array $migrations,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {
        $this->files = new RestoredFiles($paths->root, $work);
    }

    /**
     * Whether a request is exchanging an installation now. Told without
     * its database, which is being replaced.
     */
    public static function isExchanging(Paths $paths): bool
    {
        $handle = @fopen($paths->storage(self::LOCK), 'c');

        if ($handle === false) {
            return false;
        }

        $taken = ! flock($handle, LOCK_EX | LOCK_NB, $wouldBlock) && $wouldBlock === 1;
        fclose($handle);

        return $taken;
    }

    /**
     * Whether `$job` waits for its exchange, which cannot run inside an
     * operation's transaction.
     */
    public static function isReadyToSwap(Job $job): bool
    {
        return $job->kind === self::KIND && $job->state->runs() && ($job->data['stage'] ?? null) === 'swap';
    }

    /**
     * @throws ResourceNotFound when there is no such backup
     * @throws OperationConflict when it cannot be restored here: `backup_invalid`, `backup_newer`, `other_database`, `other_prefix`, `no_space`, `unheld_files` (with the first `files`); or not now: `backup_running`, `update_running`
     */
    public function start(string $file, string $actorId): Job
    {
        $backup = $this->backups->find($file) ?? throw new ResourceNotFound(sprintf('Backup "%s" does not exist.', $file));
        $manifest = $this->manifest($file);
        $this->checkRestorable($manifest, $backup);

        if ($this->jobs->inStates(JobState::active(), subject: ReleaseInstaller::SUBJECT) !== []) {
            throw new OperationConflict('update_running');
        }

        $unheld = $this->unheld($manifest->media);

        if ($unheld !== []) {
            throw new OperationConflict('unheld_files', ['files' => $unheld]);
        }

        $job = $this->jobs->inStates(JobState::active(), subject: BackupBuilder::SUBJECT) !== [] ? null : $this->jobs->create(
            self::KIND,
            self::SUBJECT,
            JobState::Converting,
            ['file' => $file],
            count($manifest->files),
            $actorId,
            ['file' => $file, 'createdAt' => $backup->createdAt, 'stage' => 'extract', 'problems' => [], 'problemCount' => 0],
        );

        if ($job === null) {
            throw new OperationConflict('backup_running');
        }

        $this->clearWork();

        return $job;
    }

    /**
     * Runs one batch, except the exchange, which is `swap()`'s.
     */
    public function run(Job $job, BatchLimits $limits): Job
    {
        try {
            return match ($job->data['stage'] ?? 'extract') {
                'extract' => $this->extract($job, $limits),
                'database' => $this->prepareDatabase($job, $limits),
                'safety' => $this->backUp($job),
                'check' => $this->checkBackup($job),
                default => $job,
            };
        } catch (BackupFailed|UpdateFailed $exception) {
            $this->logger->warning('Restoring a backup stopped: ' . $exception->getMessage(), ['exception' => $exception]);

            return $job->withError($exception->reason);
        } catch (OperationConflict $exception) {
            return $job->withError($exception->reason);
        } catch (Throwable $exception) {
            $this->logger->error('Restoring a backup failed: ' . $exception->getMessage(), ['exception' => $exception]);

            return $job->withError('unexpected');
        }
    }

    /**
     * Exchanges the installation for the backup, outside any transaction.
     * Returns the job as it ends (`done`, in a database that no longer
     * has it), as it goes on when it could not be exchanged, or null when
     * another request is at it.
     */
    public function swap(string $id): ?Job
    {
        try {
            $lock = $this->lock();
        } catch (BackupFailed $exception) {
            $this->logger->error('Exchanging the installation for a backup failed: ' . $exception->getMessage(), ['exception' => $exception]);

            return $this->jobs->find($id)?->withError($exception->reason);
        }

        if ($lock === null) {
            return null;
        }

        try {
            LongRequest::allow(300);
            $job = $this->jobs->find($id);

            if ($job === null || ! self::isReadyToSwap($job)) {
                return null;
            }

            $now = $this->clock->now();

            if (($this->work->readJson(self::READY)['job'] ?? null) !== $job->id) {
                $this->leaveMaintenance();

                // An exchange that was undone: what its migrations did to the backup's tables goes with them.
                return is_file($this->files->path($this->databaseFile()))
                    ? $this->toStage($job, 'database')
                    : $job->withState(JobState::Failed)->withError('unexpected');
            }

            // It lapsed while nobody ran the job: what people saved since is in no backup.
            if ($this->maintenance->reason($now) !== Maintenance::RESTORING) {
                return $this->toStage($job, 'safety');
            }

            // Someone may have put them there since it started.
            $unheld = $this->unheld(($job->data['media'] ?? null) === true);

            if ($unheld !== []) {
                return $job->advanced(null, 0, 0, ['files' => $unheld] + $job->report, $job->data)->withError('unheld_files');
            }

            try {
                $this->files->emptyPrevious();
                $plan = $this->files->plan(($job->data['media'] ?? null) === true);
                $this->maintenance->enter($now, Maintenance::RESTORE);
                $this->work->writeJson(self::JOURNAL, ['job' => $job->id] + $plan);
                $this->files->exchange($plan['out'], $plan['in']);
                $this->database()->replace();
            } catch (Throwable $exception) {
                $this->logger->error('Exchanging the installation for a backup failed: ' . $exception->getMessage(), ['exception' => $exception]);

                if (! $this->settle()) {
                    return $job->withError($exception instanceof BackupFailed ? $exception->reason : 'swap_failed');
                }
            }

            $this->settle();

            return $job->advanced(null, 1, 1, ['stage' => 'done'] + $job->report, [])->withState(JobState::Done);
        } finally {
            fclose($lock);
        }
    }

    /**
     * Finishes or undoes an exchange a request left halfway, unless one is
     * at it now.
     *
     * @throws BackupFailed when the lock cannot be taken
     */
    public function recover(): void
    {
        $lock = $this->lock();

        if ($lock === null) {
            return;
        }

        try {
            $this->settle();
        } catch (Throwable $exception) {
            // Nothing is served meanwhile; the next request tries again.
            $this->logger->error('A restore that stopped halfway could not be undone: ' . $exception->getMessage(), ['exception' => $exception]);
        } finally {
            fclose($lock);
        }
    }

    /**
     * Stops a restore that exchanged nothing, with the backup it was making.
     *
     * @throws OperationConflict `restoring` while its exchange runs
     */
    public function cancel(Job $job): Job
    {
        try {
            $lock = $this->lock() ?? throw new OperationConflict('restoring');
        } catch (BackupFailed) {
            // Where files cannot be locked, nothing is ever exchanged.
            $lock = null;
        }

        try {
            if ($this->work->readJson(self::JOURNAL) !== null) {
                throw new OperationConflict('restoring');
            }

            $this->cancelInner($job);
            $this->clearWork();
            $this->leaveMaintenance();

            return $job->withState(JobState::Cancelled);
        } finally {
            if ($lock !== null) {
                fclose($lock);
            }
        }
    }

    /**
     * @throws BackupFailed
     */
    private function extract(Job $job, BatchLimits $limits): Job
    {
        $file = self::text($job->input, 'file');
        $backup = $this->backups->find($file);

        if ($backup === null) {
            return $job->withState(JobState::Failed)->withError('not_found');
        }

        $reader = ZipReader::open($this->backups->path($file));

        try {
            $entries = $reader->entries();
            $manifest = self::read($reader);
            $total = count($manifest->files);
            $index = (int) ($job->checkpoint ?? '0');
            $done = 0;

            while ($index < $total && $limits->allows($done)) {
                $expected = $manifest->files[$index];
                $entry = $entries[$expected->path] ?? null;
                $problem = $entry === null ? 'missing' : $this->files->extract($reader, $entry, $expected);

                if ($problem !== null) {
                    $this->backups->save($backup->verified($this->clock->now()->format('Y-m-d\TH:i:s\Z'), false));
                    $this->clearWork();

                    return $job
                        ->advanced(null, $index, $total, ['problems' => [['path' => $expected->path, 'problem' => $problem]], 'problemCount' => 1] + $job->report, [])
                        ->withState(JobState::Failed)
                        ->withError('damaged');
                }

                [$index, $done] = [$index + 1, $done + 1];
            }

            $data = ['stage' => 'extract', 'media' => $manifest->media];

            return $index < $total
                ? $job->advanced((string) $index, $index, $total, $job->report, $data)
                : $this->toStage($job->advanced(null, $total, $total, $job->report, $data), 'database');
        } finally {
            $reader->close();
        }
    }

    /**
     * @throws BackupFailed
     */
    private function prepareDatabase(Job $job, BatchLimits $limits): Job
    {
        $file = $this->files->path($this->databaseFile());
        $next = $this->database()->prepare((int) ($job->checkpoint ?? '0'), $limits);

        if ($next !== null) {
            return $job->advanced((string) $next, $next, (int) @filesize($file), $job->report, $job->data);
        }

        $this->work->writeJson(self::READY, ['job' => $job->id]);

        return $this->toStage($job, 'safety');
    }

    /**
     * One batch of the backup of the installation as it is now.
     */
    private function backUp(Job $job): Job
    {
        $now = $this->clock->now();
        $held = $this->maintenance->reason($now);

        if ($held !== null && $held !== Maintenance::RESTORING) {
            return $job->withError('update_running');
        }

        $id = $job->data['backupJob'] ?? null;

        if ($held === null || ! is_string($id)) {
            // The first batch, or one after maintenance lapsed: the copy has to be whole.
            $this->cancelInner($job);
            $this->maintenance->enter($now, Maintenance::RESTORING);
            $making = $this->builder->start(($job->data['media'] ?? null) === true, BackupReason::beforeRestore(), $job->createdBy, $now, self::text($job->input, 'file'));

            return $job->advanced(null, 0, 0, $job->report, ['backupJob' => $making->id] + $job->data);
        }

        $this->maintenance->enter($now, Maintenance::RESTORING);
        $backup = $this->jobs->lock($id);

        if ($backup === null || ! $backup->state->runs()) {
            return $this->toStage($job, 'safety')->withError('backup_failed');
        }

        $ran = $this->jobs->save($this->builder->run($backup, new BatchLimits(seconds: BackupBuilder::BATCH_SECONDS)));

        if ($ran->error !== null) {
            return $job->withError($ran->error);
        }

        if ($ran->state !== JobState::Done) {
            return $job->advanced(null, $ran->processed, $ran->total, $job->report, $job->data);
        }

        $file = self::text($ran->report, 'file');

        return $this->toStage($job->advanced(null, 0, 0, ['safety' => $file] + $job->report, $job->data), 'check');
    }

    /**
     * One batch of checking that backup, the only way back.
     */
    private function checkBackup(Job $job): Job
    {
        $now = $this->clock->now();

        if ($this->maintenance->reason($now) !== Maintenance::RESTORING) {
            $this->cancelInner($job);

            return $this->toStage($job, 'safety');
        }

        $this->maintenance->enter($now, Maintenance::RESTORING);
        $id = $job->data['backupJob'] ?? null;
        $check = is_string($id) ? $this->jobs->lock($id) : null;

        if ($check === null) {
            $started = $this->verifier->start(self::text($job->report, 'safety'), $job->createdBy);

            return $job->advanced(null, 0, 0, $job->report, ['backupJob' => $started->id] + $job->data);
        }

        $ran = $this->jobs->save($this->verifier->run($check, new BatchLimits(seconds: BackupBuilder::BATCH_SECONDS)));

        if ($ran->error !== null) {
            return $job->withError($ran->error);
        }

        if ($ran->state !== JobState::Done) {
            return $job->advanced(null, $ran->processed, $ran->total, $job->report, $job->data);
        }

        return ($ran->report['valid'] ?? null) === true
            ? $this->toStage($job, 'swap')
            : $this->toStage($job, 'safety')->withError('backup_failed');
    }

    /**
     * The first files the exchange would lose, as text.
     *
     * @return list<string>
     */
    private function unheld(bool $media): array
    {
        return array_map(
            static fn(string $path): string => mb_scrub($path, 'UTF-8'),
            array_slice((new BackupSources($this->paths))->unheld($media), 0, self::FILES_TOLD),
        );
    }

    /**
     * The job at the start of `$stage`.
     */
    private function toStage(Job $job, string $stage): Job
    {
        return $job->advanced(null, 0, 0, ['stage' => $stage] + $job->report, ['stage' => $stage, 'media' => $job->data['media'] ?? false]);
    }

    /**
     * Ends the exchange the journal tells of, with the lock held: undone,
     * or finished when the database is the backup's. Answers whether it is.
     *
     * @throws BackupFailed|UpdateFailed when the files cannot go back; everything stays in maintenance
     */
    private function settle(): bool
    {
        $journal = $this->work->readJson(self::JOURNAL);
        $restored = false;

        if ($journal !== null) {
            $restored = $this->jobs->find(self::text($journal, 'job')) === null;

            if (! $restored) {
                // The next try gets the backup's database ready again.
                $this->work->delete(self::READY);
                $this->files->undo(self::paths($journal['out'] ?? null), self::paths($journal['in'] ?? null));
            }

            $this->work->delete(self::JOURNAL);
        }

        $this->leaveMaintenance();

        if ($restored) {
            $this->clearWork();
        }

        return $restored;
    }

    private function leaveMaintenance(): void
    {
        $this->maintenance->leaveFor(Maintenance::RESTORE, Maintenance::RESTORING);
    }

    /**
     * Removes what a restore left: best effort, since the next one starts
     * by removing it too.
     */
    private function clearWork(): void
    {
        try {
            // First, so nothing half removed is ever taken for ready.
            $this->work->delete(self::READY);
            $this->work->delete('files');
            $this->work->delete('previous');
            $this->work->delete('displaced');
            $this->database()->clean();
        } catch (Throwable $exception) {
            $this->logger->warning('Could not remove what a restore left: ' . $exception->getMessage(), ['exception' => $exception]);
        }
    }

    /**
     * Cancels the backup or check this job was running, if any.
     */
    private function cancelInner(Job $job): void
    {
        $id = $job->data['backupJob'] ?? null;
        $inner = is_string($id) ? $this->jobs->lock($id) : null;

        if ($inner !== null && $inner->state->isActive()) {
            $this->jobs->save($inner->withState(JobState::Cancelled));
            $this->backups->removeWork();
        }
    }

    /**
     * @throws OperationConflict `backup_newer`, `backup_invalid`
     */
    private function manifest(string $file): BackupManifest
    {
        $reader = null;

        try {
            $reader = ZipReader::open($this->backups->path($file));

            return self::read($reader);
        } catch (BackupFailed $exception) {
            throw new OperationConflict($exception->reason === 'backup_newer' ? 'backup_newer' : 'backup_invalid');
        } finally {
            $reader?->close();
        }
    }

    /**
     * @throws BackupFailed
     */
    private static function read(ZipReader $reader): BackupManifest
    {
        $entry = $reader->entries()[BackupManifest::FILE] ?? throw new BackupFailed('unreadable', 'The archive has no manifest.');

        return BackupManifest::parse($reader->contents($entry));
    }

    /**
     * @throws OperationConflict
     */
    private function checkRestorable(BackupManifest $manifest, Backup $backup): void
    {
        $names = array_map(static fn(ArchivedFile $file): string => $file->path, $manifest->files);
        $unknown = array_filter($names, static fn(string $path): bool => ! RestoredFiles::accepts($path, $manifest->database));
        $free = $this->backups->freeBytes();
        $refusal = match (true) {
            version_compare($manifest->version, Application::VERSION, '>') => 'backup_newer',
            $manifest->driver !== $this->config->database->driver->value => 'other_database',
            $manifest->prefix !== $this->config->database->prefix => 'other_prefix',
            $manifest->database !== $this->databaseFile(), ! in_array($manifest->database, $names, true), $unknown !== [] => 'backup_invalid',
            // Its files extracted, and as much again for the backup made before.
            $free !== null && $free < 2 * $backup->bytes => 'no_space',
            default => null,
        };

        if ($refusal !== null) {
            throw new OperationConflict($refusal);
        }
    }

    private function databaseFile(): string
    {
        return $this->config->database->driver === DatabaseDriver::Sqlite ? 'database.sqlite' : 'database.sql';
    }

    private function database(): RestoredDatabase
    {
        $file = $this->files->path($this->databaseFile());

        return $this->config->database->driver === DatabaseDriver::Sqlite
            ? new RestoredSqlite($this->config->database, $this->paths->root, $file, $this->migrations)
            : new RestoredMysql($this->config->database, $this->paths->root, $file, $this->migrations, $this->paths->storage('migrate.lock'), new RestoreTables($this->work));
    }

    /**
     * Held by whoever exchanges, undoes, or removes the work files, until
     * closed; null when another request has it.
     *
     * @return resource|null
     *
     * @throws BackupFailed `write_failed` when the server cannot lock files
     */
    private function lock()
    {
        $handle = @fopen($this->paths->storage(self::LOCK), 'c');

        if ($handle === false) {
            throw new BackupFailed('write_failed', 'Could not open storage/restore.lock.');
        }

        if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            return $handle;
        }

        fclose($handle);

        return $wouldBlock === 1 ? null : throw new BackupFailed('write_failed', 'The server cannot lock storage/restore.lock.');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * @return list<string>
     */
    private static function paths(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
