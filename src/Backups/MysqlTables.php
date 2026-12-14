<?php

declare(strict_types=1);

namespace Croon\Backups;

use Croon\Database\Connection;

/**
 * Reads Croon's tables from MySQL for a dump: those of `CroonTables` and
 * of the packages installed here, with the installation's prefix, so other
 * applications sharing the database are left out even when their tables
 * share the prefix. Rows
 * come in primary key order, after a key, through the operation's own
 * connection, so each batch reads one consistent snapshot.
 */
final readonly class MysqlTables implements DumpSource
{
    public function __construct(
        private Connection $connection,
        private string $prefix,
    ) {}

    public function tables(): array
    {
        $tables = array_map(static fn(array $row): mixed => array_values($row)[0] ?? null, $this->connection->fetchAll('SHOW TABLES'));
        $migrations = array_column($this->connection->fetchAll('SELECT id FROM ' . $this->connection->table('migrations')), 'id');

        return CroonTables::among(
            array_values(array_filter($tables, is_string(...))),
            $this->prefix,
            array_values(array_filter($migrations, is_string(...))),
        );
    }

    public function createStatement(string $table): string
    {
        $row = $this->connection->fetchAll('SHOW CREATE TABLE ' . SqlDumpWriter::identifier($table))[0] ?? [];
        $statement = $row['Create Table'] ?? null;

        return is_string($statement) ? $statement : throw new BackupFailed('database_copy_failed', sprintf('Could not read how "%s" is made.', $table));
    }

    public function primaryKey(string $table): array
    {
        $columns = [];

        foreach ($this->connection->fetchAll('SHOW KEYS FROM ' . SqlDumpWriter::identifier($table) . " WHERE Key_name = 'PRIMARY'") as $key) {
            if (is_string($key['Column_name'] ?? null)) {
                $columns[is_numeric($key['Seq_in_index'] ?? null) ? (int) $key['Seq_in_index'] : count($columns)] = $key['Column_name'];
            }
        }

        ksort($columns);
        $columns = array_values($columns);

        return $columns !== [] ? $columns : throw new BackupFailed('database_copy_failed', sprintf('"%s" has no primary key.', $table));
    }

    public function rows(string $table, ?array $after, int $limit): array
    {
        $condition = PrivateRows::keepCondition(substr($table, strlen($this->prefix)));

        if ($condition === false) {
            return [];
        }

        $key = array_map(SqlDumpWriter::identifier(...), $this->primaryKey($table));
        $conditions = $condition === null ? [] : [$condition];
        $parameters = [];

        if ($after !== null) {
            foreach ($after as $index => $value) {
                $parameters["after{$index}"] = $value;
            }

            $conditions[] = '(' . implode(', ', $key) . ') > (:' . implode(', :', array_keys($parameters)) . ')';
        }

        return $this->connection->fetchAll(
            'SELECT * FROM ' . SqlDumpWriter::identifier($table)
            . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions))
            . ' ORDER BY ' . implode(', ', $key)
            . ' LIMIT ' . max(1, $limit),
            $parameters,
        );
    }
}
