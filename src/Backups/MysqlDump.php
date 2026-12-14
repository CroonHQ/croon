<?php

declare(strict_types=1);

namespace Croon\Backups;

use Croon\Jobs\BatchLimits;

/**
 * Writes an SQL dump of Croon's tables and its packages' in batches,
 * streaming rows page by page into a file, without the `mysqldump` command
 * that shared hosts do not offer. Pages follow the primary key: each continues after the
 * last key written, so rows saved or deleted between batches are never
 * written twice or make others be skipped. Each batch appends from where
 * the last saved one ended, cutting off anything a failed batch wrote
 * after it.
 */
final readonly class MysqlDump
{
    /** Rows read and written at a time; each page counts as one item of a batch. */
    public const int PAGE = 500;

    public function __construct(
        private DumpSource $source,
        private SqlDumpWriter $writer = new SqlDumpWriter(),
    ) {}

    /**
     * Continues the dump in `$file` from `$at` while `$limits` allow, and
     * returns where the next batch continues. `$header` starts a new dump.
     *
     * @throws BackupFailed
     */
    public function write(string $file, DumpPosition $at, BatchLimits $limits, string $header): DumpPosition
    {
        $handle = WorkFile::open($file, $at->bytes);

        try {
            $bytes = $at->bytes;
            $append = static function (string $text) use ($handle, &$bytes): void {
                if ($text !== '' && fwrite($handle, $text) !== strlen($text)) {
                    throw new BackupFailed('write_failed', 'Could not write the database dump; the disk may be full.');
                }

                $bytes += strlen($text);
            };

            if ($bytes === 0) {
                $append($header);
            }

            $tables = $this->source->tables();

            // A package or an update that adds tables meanwhile would leave the dump with some of them.
            if ($at->bytes > 0 && $at->tables !== $tables) {
                throw new BackupFailed('database_copy_failed', "The database's tables changed while it was being copied.");
            }

            [$table, $after, $pages] = [$at->table, $at->after, 0];

            while ($table < count($tables) && $limits->allows($pages)) {
                $name = $tables[$table];
                $key = $this->source->primaryKey($name);

                if ($after === null) {
                    $append($this->writer->table($name, $this->source->createStatement($name)));
                }

                $rows = $this->source->rows($name, $after, self::PAGE);
                $append($this->writer->insert($name, $rows));
                $pages++;
                $last = $rows === [] ? null : $rows[count($rows) - 1];

                [$table, $after] = count($rows) < self::PAGE || $last === null
                    ? [$table + 1, null]
                    : [$table, array_map(static fn(string $column): string|int|float|bool|null => is_scalar($last[$column] ?? null) ? $last[$column] : null, $key)];
            }

            $done = $table >= count($tables);

            if ($done) {
                $append($this->writer->footer());
            }

            return new DumpPosition($table, $after, $bytes, $done, $tables);
        } finally {
            fflush($handle);
            fclose($handle);
        }
    }
}
