<?php

declare(strict_types=1);

namespace Croon\Backups;

use Croon\Config\DatabaseConfig;
use Croon\Database\Connection;
use PDOException;

/**
 * A consistent copy of an SQLite database that is in use, made with
 * `VACUUM INTO` (SQLite 3.27 or later) on a connection of its own: the
 * operation that asks for it runs in a transaction, where SQLite refuses
 * to vacuum. The copy is a snapshot of what was committed when it started,
 * even while others write. Private rows (`PrivateRows`) are then deleted
 * from the copy, and the copy is vacuumed again so their bytes do not
 * linger in its free pages.
 */
final readonly class SqliteCopy
{
    public function __construct(
        private DatabaseConfig $config,
        private string $root,
    ) {}

    /**
     * @throws BackupFailed `database_copy_failed`
     */
    public function copyTo(string $target): void
    {
        if (is_file($target)) {
            @unlink($target);
        }

        try {
            Connection::open($this->config, $this->root)->execute('VACUUM INTO :target', ['target' => $target]);
            $copy = Connection::open(DatabaseConfig::sqlite($target, $this->config->prefix), $this->root);

            foreach (CroonTables::ALL as $table) {
                $condition = PrivateRows::keepCondition($table);

                if ($condition === null) {
                    continue;
                }

                $exists = $copy->fetchValue("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :name", ['name' => $this->config->prefix . $table]);

                if ((int) (is_numeric($exists) ? $exists : 0) > 0) {
                    $copy->execute('DELETE FROM ' . $copy->table($table) . ($condition === false ? '' : " WHERE NOT ({$condition})"));
                }
            }

            $copy->execute('VACUUM');
        } catch (PDOException $exception) {
            throw new BackupFailed('database_copy_failed', 'Could not copy the SQLite database: ' . $exception->getMessage(), $exception);
        }
    }
}
