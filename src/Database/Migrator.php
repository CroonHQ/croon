<?php

declare(strict_types=1);

namespace Croon\Database;

use Croon\Database\Migrations\Migrations;
use PDOException;
use RuntimeException;

/**
 * Runs the pending internal migrations and records each one.
 */
final readonly class Migrator
{
    /** @var list<Migration> */
    private array $migrations;

    /**
     * @param  list<Migration>|null  $migrations  every internal migration by default
     */
    public function __construct(
        private Connection $connection,
        ?array $migrations = null,
    ) {
        $this->migrations = $migrations ?? Migrations::all();
    }

    /**
     * Brings an existing installation up to date after its files were
     * replaced by a newer release. A lock keeps concurrent requests from
     * migrating twice; the check costs one query when nothing is pending.
     *
     * @return list<string> identifiers of the migrations that ran
     */
    public function migrateIfPending(string $lockFile): array
    {
        if ($this->pending() === []) {
            return [];
        }

        $lock = fopen($lockFile, 'c');

        if ($lock === false) {
            throw new RuntimeException(sprintf('Cannot open %s to run pending migrations.', $lockFile));
        }

        try {
            flock($lock, LOCK_EX);

            return $this->migrate();
        } finally {
            fclose($lock);
        }
    }

    /**
     * @return list<string> identifiers of the migrations that ran
     */
    public function migrate(): array
    {
        $this->createLogTable();
        $ran = [];

        foreach ($this->pending() as $migration) {
            $this->connection->transaction(static function (Connection $connection) use ($migration): void {
                $migration->up($connection);
                $connection->execute(
                    'INSERT INTO ' . $connection->table('migrations') . ' (id, ran_at) VALUES (:id, :ran_at)',
                    ['id' => $migration->id(), 'ran_at' => gmdate('Y-m-d H:i:s')],
                );
            });
            $ran[] = $migration->id();
        }

        return $ran;
    }

    /**
     * @return list<Migration> in the order they must run
     */
    private function pending(): array
    {
        try {
            $done = array_column(
                $this->connection->fetchAll('SELECT id FROM ' . $this->connection->table('migrations')),
                'id',
            );
        } catch (PDOException) {
            $done = [];
        }

        $pending = array_values(array_filter(
            $this->migrations,
            static fn(Migration $migration): bool => ! in_array($migration->id(), $done, true),
        ));
        usort($pending, static fn(Migration $a, Migration $b): int => strcmp($a->id(), $b->id()));

        return $pending;
    }

    private function createLogTable(): void
    {
        $this->connection->execute(
            'CREATE TABLE IF NOT EXISTS ' . $this->connection->table('migrations')
            . ' (id VARCHAR(191) NOT NULL PRIMARY KEY, ran_at VARCHAR(19) NOT NULL)' . $this->connection->tableOptions(),
        );
    }
}
