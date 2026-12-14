<?php

declare(strict_types=1);

namespace Croon\Backups\Restore;

use Croon\Backups\BackupFailed;
use Croon\Config\DatabaseConfig;
use Croon\Database\Connection;
use Croon\Database\Migration;
use Croon\Database\Migrator;
use Croon\Jobs\BatchLimits;
use PDOException;

/**
 * Restores an SQLite database: the backup's copy is brought up to this
 * version's tables where it was extracted, then replaces every table of
 * the database in use in one transaction. The file itself is never
 * swapped: a request that has it open would go on writing to the old one,
 * and its journal would damage the new one.
 *
 * The statements that make its tables are run as the backup has them, and
 * it may come from someone's computer, so any that do more are refused.
 */
final readonly class RestoredSqlite implements RestoredDatabase
{
    /**
     * @param  string  $file  the backup's `database.sqlite`, extracted
     * @param  list<Migration>  $migrations
     */
    public function __construct(
        private DatabaseConfig $config,
        private string $root,
        private string $file,
        private array $migrations,
    ) {}

    public function prepare(int $position, BatchLimits $limits): null
    {
        try {
            $restored = Connection::open(DatabaseConfig::sqlite($this->file, $this->config->prefix), $this->root);

            if ($restored->fetchValue('PRAGMA quick_check') !== 'ok') {
                throw new BackupFailed('database_invalid', "The backup's database is damaged.");
            }

            (new Migrator($restored, $this->migrations))->migrate();
            self::check(self::objects($restored, 'main'));

            // Whether the job that restores it is there tells which database is in use.
            $restored->fetchValue('SELECT COUNT(*) FROM ' . $restored->table('jobs') . ' WHERE id IS NULL');
        } catch (PDOException $exception) {
            throw new BackupFailed('database_invalid', "The backup's database could not be read: " . $exception->getMessage(), $exception);
        }

        return null;
    }

    public function replace(): void
    {
        $live = Connection::open($this->config, $this->root);
        // As a literal: where the host sets `open_basedir`, PHP refuses to attach a file named by a parameter.
        $live->executeLiteral(sprintf("ATTACH DATABASE '%s' AS restored", str_replace("'", "''", $this->file)));
        $current = self::objects($live, 'main');
        $restored = self::objects($live, 'restored');

        $live->transaction(static function (Connection $live) use ($current, $restored): void {
            foreach ($current as $object) {
                if ($object['type'] === 'table') {
                    $live->execute('DROP TABLE main.' . self::quoted($object['name']));
                }
            }

            foreach ($restored as $object) {
                $live->executeLiteral($object['sql']);

                if ($object['type'] === 'table') {
                    $name = self::quoted($object['name']);
                    $live->execute("INSERT INTO main.{$name} SELECT * FROM restored.{$name}");
                }
            }
        });
    }

    public function clean(): void {}

    /**
     * The tables of a database, then its indexes, with the statements that
     * make them; SQLite makes its own (`sqlite_…`, and the indexes without a
     * statement).
     *
     * @return list<array{type: string, name: string, sql: string}>
     */
    private static function objects(Connection $connection, string $database): array
    {
        $objects = [];
        $rows = $connection->fetchAll("SELECT type, name, sql FROM {$database}.sqlite_master WHERE type IN ('table', 'index') AND sql IS NOT NULL AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' ORDER BY type DESC, name");

        foreach ($rows as $row) {
            if (is_string($row['type']) && is_string($row['name']) && is_string($row['sql'])) {
                $objects[] = ['type' => $row['type'], 'name' => $row['name'], 'sql' => $row['sql']];
            }
        }

        return $objects;
    }

    /**
     * @param  list<array{type: string, name: string, sql: string}>  $objects
     *
     * @throws BackupFailed `database_invalid`
     */
    private static function check(array $objects): void
    {
        foreach ($objects as $object) {
            if (preg_match('/^CREATE (?:TABLE|(?:UNIQUE )?INDEX) [^;]*$/iD', $object['sql']) !== 1) {
                throw new BackupFailed('database_invalid', sprintf('The backup\'s database holds "%s", which Croon does not make.', $object['name']));
            }
        }
    }

    private static function quoted(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }
}
