<?php

declare(strict_types=1);

namespace Croon\Backups;

use Croon\Jobs\BatchLimits;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\OperationConflict;
use Croon\Operations\ResourceNotFound;
use Croon\Support\Clock;
use DateTimeZone;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Verifies a finished backup as a job (`backups.verify`), batch by batch:
 * the archive must be a complete ZIP with its `manifest.json`, hold every
 * file the manifest lists with the listed size, SHA-256, and the CRC-32
 * of its own directory, and nothing else. Problems are reported by path
 * (`missing`, `size`, `checksum`, `unexpected`, or `unreadable` for the
 * archive or its manifest), the first `PROBLEMS` of them with the total;
 * the outcome is kept in the backup's summary.
 */
final readonly class BackupVerifier
{
    public const string KIND = 'backups.verify';

    /** Problems kept in the report; the count covers them all. */
    public const int PROBLEMS = 20;

    public function __construct(
        private JobRepository $jobs,
        private BackupStore $store,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @throws ResourceNotFound when there is no such backup
     * @throws OperationConflict `backup_newer` for one in a newer format, which this Croon cannot verify; `backup_running` while another backup job has not ended
     */
    public function start(string $file, string $actorId): Job
    {
        if ($this->store->find($file) === null) {
            throw new ResourceNotFound(sprintf('Backup "%s" does not exist.', $file));
        }

        if ($this->isNewer($file)) {
            throw new OperationConflict('backup_newer');
        }

        return $this->jobs->create(
            self::KIND,
            BackupBuilder::SUBJECT,
            JobState::Converting,
            ['file' => $file],
            0,
            $actorId,
            ['file' => $file, 'problems' => [], 'problemCount' => 0],
        ) ?? throw new OperationConflict('backup_running');
    }

    /**
     * Runs one batch of a verification within `$limits`. A failure it does
     * not expect is logged and kept as the job's error (`unexpected`), so
     * the job can be run again or cancelled.
     */
    public function run(Job $job, BatchLimits $limits): Job
    {
        try {
            return $this->verify($job, $limits);
        } catch (Throwable $exception) {
            $this->logger->error('A backup verification batch failed: ' . $exception->getMessage(), ['exception' => $exception]);

            return $job->withError('unexpected');
        }
    }

    /**
     * Whether a newer Croon made the backup in a format this one does not
     * know: such as after a rollback. One that cannot be read is not newer,
     * it is for the verification to report.
     */
    private function isNewer(string $file): bool
    {
        $reader = null;

        try {
            $reader = ZipReader::open($this->store->path($file));
            $manifest = $reader->entries()[BackupManifest::FILE] ?? null;

            if ($manifest !== null) {
                BackupManifest::parse($reader->contents($manifest));
            }

            return false;
        } catch (BackupFailed $exception) {
            return $exception->reason === 'backup_newer';
        } finally {
            $reader?->close();
        }
    }

    private function verify(Job $job, BatchLimits $limits): Job
    {
        $file = is_string($job->input['file'] ?? null) ? $job->input['file'] : '';
        $backup = $this->store->find($file);

        if ($backup === null) {
            return $job->withState(JobState::Failed)->withError('not_found');
        }

        $report = $job->report;
        $problem = static function (string $path, string $kind) use (&$report): void {
            $count = is_int($report['problemCount'] ?? null) ? $report['problemCount'] : 0;
            $problems = is_array($report['problems'] ?? null) ? $report['problems'] : [];

            if ($count < self::PROBLEMS) {
                $problems[] = ['path' => $path, 'problem' => $kind];
            }

            $report['problems'] = $problems;
            $report['problemCount'] = $count + 1;
        };

        try {
            $reader = ZipReader::open($this->store->path($file));
        } catch (BackupFailed) {
            $problem('', 'unreadable');

            return $this->conclude($job, $backup, $report, 0);
        }

        try {
            $entries = $reader->entries();
            $manifestEntry = $entries[BackupManifest::FILE] ?? null;

            try {
                $manifest = $manifestEntry === null ? null : BackupManifest::parse($reader->contents($manifestEntry));
            } catch (BackupFailed) {
                $manifest = null;
            }

            if ($manifest === null) {
                $problem(BackupManifest::FILE, $manifestEntry === null ? 'missing' : 'unreadable');

                return $this->conclude($job, $backup, $report, 0);
            }

            $index = (int) ($job->checkpoint ?? '0');
            $total = count($manifest->files);
            $checked = 0;

            if ($index === 0) {
                $listed = array_flip(array_map(static fn(ArchivedFile $listed): string => $listed->path, $manifest->files));

                foreach (array_keys($entries) as $name) {
                    if ($name !== BackupManifest::FILE && ! isset($listed[$name])) {
                        $problem($name, 'unexpected');
                    }
                }
            }

            while ($index < $total && $limits->allows($checked)) {
                $expected = $manifest->files[$index];
                $entry = $entries[$expected->path] ?? null;
                $found = $entry === null ? 'missing' : $this->check($reader, $entry, $expected);

                if ($found !== null) {
                    $problem($expected->path, $found);
                }

                [$index, $checked] = [$index + 1, $checked + 1];
            }

            return $index >= $total
                ? $this->conclude($job, $backup, $report, $total)
                : $job->advanced((string) $index, $index, $total, $report, []);
        } finally {
            $reader->close();
        }
    }

    /**
     * The problem with one entry, or null when it matches the manifest.
     */
    private function check(ZipReader $reader, ZipEntry $entry, ArchivedFile $expected): ?string
    {
        if ($entry->size !== $expected->size || $entry->compressedSize !== $expected->size) {
            return 'size';
        }

        $sha256 = hash_init('sha256');
        $crc = hash_init('crc32b');

        try {
            $reader->read($entry, static function (string $chunk) use ($sha256, $crc): void {
                hash_update($sha256, $chunk);
                hash_update($crc, $chunk);
            });
        } catch (BackupFailed) {
            return 'unreadable';
        }

        return hash_final($sha256) === $expected->sha256 && (int) hexdec(hash_final($crc)) === $entry->crc ? null : 'checksum';
    }

    /**
     * Ends the job and keeps the outcome in the backup's summary.
     *
     * @param  array<string, mixed>  $report
     */
    private function conclude(Job $job, Backup $backup, array $report, int $total): Job
    {
        $valid = ($report['problemCount'] ?? 0) === 0;
        $at = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        try {
            $this->store->save($backup->verified($at, $valid));
        } catch (BackupFailed $exception) {
            return $job->withError($exception->reason);
        }

        return $job->advanced(null, $total, $total, [...$report, 'valid' => $valid], [])->withState(JobState::Done);
    }
}
