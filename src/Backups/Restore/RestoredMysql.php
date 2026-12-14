<?php

declare(strict_types=1);

namespace Croon\Backups\Restore;

use Croon\Backups\BackupFailed;
use Croon\Backups\MysqlTables;
use Croon\Backups\SqlDumpWriter;
use Croon\Config\DatabaseConfig;
use Croon\Database\Connection;
use Croon\Database\Migration;
use Croon\Database\Migrator;
use Croon\Jobs\BatchLimits;
use PDOException;
use Throwable;

/**
 * Restores a MySQL database: the dump is loaded batch by batch into tables
 * with a prefix of their own (`<prefix>_restoring_…`), which one
 * `RENAME TABLE` then exchanges with the ones in use, kept as
 * `<prefix>_replaced_…` until the restore ends. `RestoreTables` knows which
 * ones the restore made: only those are dropped, and one of those names
 * that another application has taken stops the restore. A backup from an
 * older version gets this version's tables after the exchange, undone if
 * that fails, with the lock of pending migrations held from before it, so
 * no other request migrates the same tables meanwhile.
 */
final readonly class RestoredMysql implements RestoredDatabase
{
    private const string LOADED = '_restoring_';

    private const string REPLACED = '_replaced_';

    /**
     * @param  string  $file  the backup's `database.sql`, extracted
     * @param  list<Migration>  $migrations
     * @param  string  $migrateLock  the one `Migrator::migrateIfPending()` takes
     */
    public function __construct(
        private DatabaseConfig $config,
        private string $root,
        private string $file,
        private array $migrations,
        private string $migrateLock,
        private RestoreTables $tables,
    ) {}

    public function prepare(int $position, BatchLimits $limits): ?int
    {
        $connection = $this->connect();

        if ($position === 0) {
            $this->drop($connection, self::LOADED);
        }

        $statements = 0;

        try {
            return (new SqlDumpReader($this->file, $this->config->prefix, $this->config->prefix . self::LOADED))->read(
                $position,
                function (string $statement, string $table) use ($connection, $limits, &$statements): bool {
                    $this->tables->claim($connection, self::LOADED, [$table]);
                    $connection->executeLiteral($statement);

                    // A batch that ran but was not saved runs again: never from a table it made, whose dropping goes first.
                    return $limits->allows(++$statements) || str_starts_with($statement, 'DROP TABLE');
                },
            );
        } catch (PDOException $exception) {
            throw new BackupFailed('database_invalid', "The backup's database could not be loaded: " . $exception->getMessage(), $exception);
        }
    }

    public function replace(): void
    {
        $connection = $this->connect();
        $start = strlen($this->config->prefix . self::LOADED);
        $loaded = array_map(static fn(string $table): string => substr($table, $start), $this->tables->of(self::LOADED));

        if (! in_array('migrations', $loaded, true) || ! in_array('jobs', $loaded, true)) {
            throw new BackupFailed('database_invalid', "The backup's database was not loaded.");
        }

        $this->drop($connection, self::REPLACED);
        $prefix = $this->config->prefix;
        $current = $this->current($connection);

        foreach (array_diff($loaded, $current) as $table) {
            if (RestoreTables::exists($connection, $prefix . $table)) {
                throw new BackupFailed('database_invalid', sprintf('The table "%s" is not Croon\'s, so a backup cannot replace it.', $prefix . $table));
            }
        }

        $lock = fopen($this->migrateLock, 'c');

        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new BackupFailed('write_failed', 'Could not hold back pending migrations.');
        }

        try {
            $this->exchange($connection, $current, $loaded);
        } finally {
            fclose($lock);
        }
    }

    public function clean(): void
    {
        $connection = $this->connect();
        $this->drop($connection, self::LOADED);
        $this->drop($connection, self::REPLACED);
    }

    /**
     * @param  list<string>  $current  tables in use, without the prefix
     * @param  list<string>  $loaded  the backup's
     */
    private function exchange(Connection $connection, array $current, array $loaded): void
    {
        $prefix = $this->config->prefix;
        $others = array_diff($this->prefixed($connection), array_map(static fn(string $table): string => $prefix . $table, $current));
        $this->tables->claim($connection, self::REPLACED, $this->marked(self::REPLACED, $current));
        $connection->executeLiteral('RENAME TABLE ' . implode(', ', [
            ...array_map(static fn(string $table): string => self::renamed($prefix . $table, $prefix . self::REPLACED . $table), $current),
            ...array_map(static fn(string $table): string => self::renamed($prefix . self::LOADED . $table, $prefix . $table), $loaded),
        ]));

        try {
            (new Migrator(Connection::open($this->config, $this->root), $this->migrations))->migrate();
        } catch (Throwable $exception) {
            $this->dropMade($connection, [...$others, ...array_map(static fn(string $table): string => $prefix . $table, $loaded)]);
            $connection->executeLiteral('RENAME TABLE ' . implode(', ', [
                ...array_map(static fn(string $table): string => self::renamed($prefix . $table, $prefix . self::LOADED . $table), $loaded),
                ...array_map(static fn(string $table): string => self::renamed($prefix . self::REPLACED . $table, $prefix . $table), $current),
            ]));

            throw $exception;
        }
    }

    /**
     * Drops the tables the migrations made after the exchange, so undoing it
     * writes nothing down. What they did to the loaded ones stays, so these
     * are loaded again before the next try. `$known` are the tables that
     * were there before the migrations.
     *
     * @param  list<string>  $known
     */
    private function dropMade(Connection $connection, array $known): void
    {
        foreach (array_diff((new MysqlTables($connection, $this->config->prefix))->tables(), $known) as $table) {
            $connection->executeLiteral('DROP TABLE ' . SqlDumpWriter::identifier($table));
        }
    }

    /**
     * A connection of its own, set as the dump's header asks: statements on
     * tables end any transaction, so it never shares the operation's.
     */
    private function connect(): Connection
    {
        $connection = Connection::open($this->config, $this->root);
        $connection->executeLiteral('SET FOREIGN_KEY_CHECKS = 0');
        $connection->executeLiteral("SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO'");

        return $connection;
    }

    /**
     * Every table of the database whose name starts with the
     * installation's prefix, whoever made it.
     *
     * @return list<string>
     */
    private function prefixed(Connection $connection): array
    {
        return array_values(array_filter(
            array_map(static fn(array $row): mixed => array_values($row)[0] ?? null, $connection->fetchAll('SHOW TABLES')),
            fn(mixed $table): bool => is_string($table) && str_starts_with($table, $this->config->prefix),
        ));
    }

    /**
     * Croon's tables in use and its packages', without the prefix.
     *
     * @return list<string>
     */
    private function current(Connection $connection): array
    {
        return array_map(
            fn(string $table): string => substr($table, strlen($this->config->prefix)),
            (new MysqlTables($connection, $this->config->prefix))->tables(),
        );
    }

    /**
     * The names `$tables` have while marked `$mark`.
     *
     * @param  list<string>  $tables  without the prefix
     * @return list<string>
     */
    private function marked(string $mark, array $tables): array
    {
        return array_map(fn(string $table): string => $this->config->prefix . $mark . $table, $tables);
    }

    private function drop(Connection $connection, string $mark): void
    {
        foreach ($this->tables->of($mark) as $table) {
            $connection->executeLiteral('DROP TABLE IF EXISTS ' . SqlDumpWriter::identifier($table));
        }

        $this->tables->forget($mark);
    }

    private static function renamed(string $from, string $to): string
    {
        return SqlDumpWriter::identifier($from) . ' TO ' . SqlDumpWriter::identifier($to);
    }
}
