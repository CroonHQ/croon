<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * Where an SQL dump reads tables from: a MySQL database (`MysqlTables`),
 * kept behind this boundary so the dump's batching is tested without a
 * server.
 */
interface DumpSource
{
    /**
     * Croon's tables and its packages' (`CroonTables`), with their prefix,
     * in a stable order.
     *
     * @return list<string>
     */
    public function tables(): array;

    /**
     * The statement that creates `$table` as it is now.
     */
    public function createStatement(string $table): string;

    /**
     * The columns of `$table`'s primary key, in order.
     *
     * @return non-empty-list<string>
     *
     * @throws BackupFailed when the table has none
     */
    public function primaryKey(string $table): array;

    /**
     * Up to `$limit` rows of `$table` whose primary key comes after
     * `$after` (the key's values, in order; null for the first rows), in
     * key order, without the private rows a backup never holds
     * (`PrivateRows`).
     *
     * @param  list<scalar|null>|null  $after
     * @return list<array<string, mixed>>
     */
    public function rows(string $table, ?array $after, int $limit): array;
}
