<?php

declare(strict_types=1);

namespace Croon\Backups;

use Croon\Application;
use Croon\Config\Config;
use Croon\Config\DatabaseDriver;
use Croon\Database\Connection;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\OperationConflict;
use Croon\Paths;
use Croon\Project\ProjectSettingsEditor;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use SplFileObject;
use Throwable;

/**
 * Makes a backup as a job (`backups.create`), batch by batch, so it fits
 * shared hosting's time limits however large the media library is:
 *
 * 1. `database`: a consistent copy of the database (`SqliteCopy`), or a
 *    MySQL dump written page by page across batches (`MysqlDump`),
 *    becomes the archive's first entry, `database.sqlite` or
 *    `database.sql`; then the files to add are listed once
 *    (`BackupSources`).
 * 2. `files`: each batch adds files from that list to the archive, from
 *    the job's checkpoint; a file deleted meanwhile, or whose name is not
 *    UTF-8, is left out and listed as such in the manifest.
 * 3. `finish`: `manifest.json` (`BackupManifest`) and the central
 *    directory complete the archive, which moves to `storage/backups/`;
 *    backups beyond the project's `keepBackups` are deleted, oldest first.
 *
 * Work files live under `storage/backups/work/`, named after the job, and
 * every batch first cuts them back to what the last saved batch recorded,
 * so a batch that failed halfway runs again cleanly. Moving the archive
 * into place cannot wait for the batch's transaction, so a batch that
 * finds its backup already in place (its last run moved it, then failed to
 * save) only completes the job. A step that fails leaves the job where it
 * was, with the reason as its error (`write_failed`,
 * `database_copy_failed`, or `unexpected`, which is logged), to be run
 * again or cancelled.
 */
final readonly class BackupBuilder
{
    public const string KIND = 'backups.create';

    /** The subject of every backup job: one at a time, verifications included. */
    public const string SUBJECT = 'backups';

    /**
     * How long one batch may run. Short: on SQLite it holds the database's
     * write lock, and editors saving meanwhile wait for it.
     */
    public const float BATCH_SECONDS = 2.0;

    public function __construct(
        private Paths $paths,
        private Config $config,
        private Connection $connection,
        private JobRepository $jobs,
        private BackupStore $store,
        private ProjectSettingsEditor $settings,
        private ContentCounter $counter,
        private LoggerInterface $logger,
    ) {}

    /**
     * Starts a backup, with the media library when `$media`, made for
     * `$reason`. Finishing it never deletes `$protect`, however old: the
     * backup being restored when this one is made before restoring it.
     *
     * @throws OperationConflict `backup_running` while another backup job has not ended
     */
    public function start(bool $media, BackupReason $reason, string $actorId, DateTimeImmutable $now, ?string $protect = null): Job
    {
        $file = BackupStore::nameFor($now);
        $job = $this->jobs->create(
            self::KIND,
            self::SUBJECT,
            JobState::Converting,
            ['media' => $media, 'reason' => $reason->toArray(), ...($protect === null ? [] : ['protect' => $protect])],
            0,
            $actorId,
            ['file' => $file, 'media' => $media, 'stage' => 'database', 'bytes' => 0, 'skipped' => 0],
        );

        if ($job === null) {
            throw new OperationConflict('backup_running');
        }

        // Work files of backups that ended without finishing.
        $this->store->removeWork($job->id);

        return $job;
    }

    /**
     * Runs one batch of a backup within `$limits`.
     */
    public function run(Job $job, BatchLimits $limits): Job
    {
        $zip = null;

        try {
            $published = $this->store->find(self::fileOf($job));

            if ($published !== null && $published->job === $job->id) {
                return $this->complete($job, $job->report, $job->total, $published);
            }

            $zip = ZipWriter::open($this->store->workPath($job->id, 'zip'), ZipProgress::fromArray(self::section($job->data, 'zip')));

            return $this->advance($job, $zip, $limits);
        } catch (BackupFailed $exception) {
            return $job->withError($exception->reason);
        } catch (Throwable $exception) {
            $this->logger->error('A backup batch failed: ' . $exception->getMessage(), ['exception' => $exception]);

            return $job->withError('unexpected');
        } finally {
            $zip?->close();
        }
    }

    /**
     * @throws BackupFailed
     */
    private function advance(Job $job, ZipWriter $zip, BatchLimits $limits): Job
    {
        $report = $job->report;
        $data = $job->data;
        $stage = is_string($data['stage'] ?? null) ? $data['stage'] : 'database';
        $index = (int) ($job->checkpoint ?? '0');
        $processed = $job->processed;
        $total = $job->total;
        $done = 0;
        $listed = new ListedFiles($this->store->workPath($job->id, 'list'), is_int($data['listed'] ?? null) ? $data['listed'] : 0);

        if ($stage === 'database') {
            [$finished, $data] = $this->copyDatabase($job, $zip, $listed, $limits, $data);

            if ($finished) {
                $files = $this->listFiles($job);
                [$stage, $index, $processed, $total, $done] = ['files', 0, 1, $files + 1, 1];
                $data['files'] = $files;
            }
        }

        if ($stage === 'files') {
            $files = is_int($data['files'] ?? null) ? $data['files'] : 0;
            $list = new SplFileObject($this->store->workPath($job->id, 'files'), 'rb');
            $list->seek($index);

            while ($index < $files && $limits->allows($done)) {
                $line = $list->current();
                $path = rawurldecode(is_string($line) ? rtrim($line, "\n") : '');
                $source = $this->paths->root . '/' . $path;

                if (! mb_check_encoding($path, 'UTF-8')) {
                    $listed->skip($path, 'name_encoding');
                } elseif (is_file($source)) {
                    $listed->add($zip->addFile($path, $source));
                } else {
                    $listed->skip($path, 'missing');
                }

                $list->next();
                [$index, $processed, $done] = [$index + 1, $processed + 1, $done + 1];
            }

            $stage = $index >= $files ? 'finish' : 'files';
        }

        $report['stage'] = $stage;
        $report['bytes'] = $zip->progress()->archiveBytes;

        if ($stage === 'finish' && $limits->allows($done)) {
            return $this->finish($job, $zip, $listed, $report, $processed);
        }

        $data['stage'] = $stage;
        $data['zip'] = $zip->progress()->toArray();
        $data['listed'] = $listed->bytes();

        return $job->advanced((string) $index, $processed, $total, $report, $data);
    }

    /**
     * Copies the database into the archive: SQLite in one go, MySQL one
     * part of its dump per batch. Returns whether the copy is complete,
     * with the job's data to save.
     *
     * @param  array<string, mixed>  $data
     * @return array{bool, array<string, mixed>}
     *
     * @throws BackupFailed
     */
    private function copyDatabase(Job $job, ZipWriter $zip, ListedFiles $listed, BatchLimits $limits, array $data): array
    {
        if ($this->config->database->driver === DatabaseDriver::Sqlite) {
            $copy = $this->store->workPath($job->id, 'sqlite');
            (new SqliteCopy($this->config->database, $this->paths->root))->copyTo($copy);
            $listed->add($zip->addFile('database.sqlite', $copy));
            @unlink($copy);

            return [true, $data];
        }

        $dumpFile = $this->store->workPath($job->id, 'sql');
        $dump = new MysqlDump(new MysqlTables($this->connection, $this->config->database->prefix));
        $at = $dump->write($dumpFile, DumpPosition::fromArray(self::section($data, 'dump')), $limits, (new SqlDumpWriter())->header(
            Application::VERSION,
            $job->createdAt . ' UTC',
            $this->config->database->prefix,
        ));
        $data['dump'] = $at->toArray();

        if (! $at->done) {
            return [false, $data];
        }

        $listed->add($zip->addFile('database.sql', $dumpFile));
        @unlink($dumpFile);

        return [true, $data];
    }

    /**
     * Writes the list of files to add, one URL-encoded path per line (so
     * any name fits on one), and returns how many there are.
     *
     * @throws BackupFailed
     */
    private function listFiles(Job $job): int
    {
        $files = (new BackupSources($this->paths))->list(($job->input['media'] ?? null) === true);
        $lines = implode('', array_map(static fn(string $file): string => rawurlencode($file) . "\n", $files));

        if (@file_put_contents($this->store->workPath($job->id, 'files'), $lines) === false) {
            throw new BackupFailed('write_failed', 'Could not write the list of files to back up.');
        }

        return count($files);
    }

    /**
     * Completes the archive with its manifest and moves it into place.
     *
     * @param  array<string, mixed>  $report
     *
     * @throws BackupFailed
     */
    private function finish(Job $job, ZipWriter $zip, ListedFiles $listed, array $report, int $processed): Job
    {
        $createdAt = str_replace(' ', 'T', $job->createdAt) . 'Z';
        $driver = $this->config->database->driver;
        [$files, $skipped] = $listed->all();
        $manifest = new BackupManifest(
            Application::VERSION,
            $createdAt,
            $this->config->installationId,
            $driver->value,
            $this->config->database->prefix,
            $driver === DatabaseDriver::Sqlite ? 'database.sqlite' : 'database.sql',
            ($job->input['media'] ?? null) === true,
            $files,
            $skipped,
            BackupReason::fromArray($job->input['reason'] ?? null),
            $this->counter->count(),
        );
        $zip->addString(BackupManifest::FILE, $manifest->toJson(), time());
        $zip->finish();
        $backup = new Backup(self::fileOf($job), $job->id, $createdAt, $zip->progress()->archiveBytes, $driver->value, $manifest->media, $manifest->counts(), $manifest->reason, content: $manifest->content);
        $this->store->publish($this->store->workPath($job->id, 'zip'), $backup);

        return $this->complete($job, [...$report, 'skipped' => count($skipped)], $processed, $backup);
    }

    /**
     * Ends a job whose backup is in place: applies the number of backups to
     * keep and removes the work files. Run again, it changes nothing more.
     *
     * @param  array<string, mixed>  $report
     */
    private function complete(Job $job, array $report, int $processed, Backup $backup): Job
    {
        $protect = $job->input['protect'] ?? null;
        $removed = $this->store->prune($this->settings->get()->keepBackups, is_string($protect) ? $protect : null);
        $this->store->removeWork();

        return $job
            ->advanced(null, $processed, $processed, [...$report, 'stage' => 'done', 'bytes' => $backup->bytes, 'backup' => $backup->toArray(), 'removed' => $removed], [])
            ->withState(JobState::Done);
    }

    private static function fileOf(Job $job): string
    {
        $file = $job->report['file'] ?? null;

        return is_string($file) ? $file : BackupStore::nameFor(new DateTimeImmutable());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<mixed>
     */
    private static function section(array $data, string $key): array
    {
        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }
}
