<?php

declare(strict_types=1);

namespace Croon\Backups\Restore;

use Croon\Backups\BackupFailed;
use Croon\Database\Connection;
use Croon\Update\UpdateFailed;
use Croon\Update\UpdateStore;

/**
 * The tables a MySQL restore makes beside the ones in use, written down in
 * `storage/restore/tables.json` before each exists. The database may be
 * shared with other applications, and a table's name does not tell whose it
 * is, so a restore that goes on, starts again, or cleans up after one that
 * stopped halfway drops the tables written here and no others.
 */
final readonly class RestoreTables
{
    private const string FILE = 'tables.json';

    /**
     * @param  UpdateStore  $work  `storage/restore/`
     */
    public function __construct(private UpdateStore $work) {}

    /**
     * The tables written down under `$mark`, as the database names them.
     *
     * @return list<string>
     */
    public function of(string $mark): array
    {
        $tables = ($this->work->readJson(self::FILE) ?? [])[$mark] ?? null;

        return is_array($tables) ? array_values(array_filter($tables, is_string(...))) : [];
    }

    /**
     * Writes down tables about to be made, so they are the restore's from
     * then on; those it has already stay as they are.
     *
     * @param  list<string>  $tables
     *
     * @throws BackupFailed `database_invalid` when one exists and the restore did not make it
     * @throws UpdateFailed `write_failed`
     */
    public function claim(Connection $connection, string $mark, array $tables): void
    {
        $claimed = $this->of($mark);
        $new = array_values(array_diff($tables, $claimed));

        foreach ($new as $table) {
            if (self::exists($connection, $table)) {
                throw new BackupFailed('database_invalid', sprintf('The table "%s" is not Croon\'s, so a backup cannot replace it.', $table));
            }
        }

        if ($new !== []) {
            $this->write($mark, [...$claimed, ...$new]);
        }
    }

    /**
     * @throws UpdateFailed `write_failed`
     */
    public function forget(string $mark): void
    {
        if ($this->of($mark) !== []) {
            $this->write($mark, []);
        }
    }

    public static function exists(Connection $connection, string $table): bool
    {
        return $connection->fetchValue('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :name', ['name' => $table]) !== null;
    }

    /**
     * @param  list<string>  $tables
     *
     * @throws UpdateFailed `write_failed`
     */
    private function write(string $mark, array $tables): void
    {
        $this->work->writeJson(self::FILE, [$mark => $tables] + ($this->work->readJson(self::FILE) ?? []));
    }
}
