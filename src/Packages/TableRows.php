<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Database\Connection;
use Croon\Users\Role;

/**
 * Copies rows of Croon's own tables in and out of a package as plain
 * values by column, so they read alike on SQLite and MySQL: only the
 * columns named, each a string, an integer, or null, and written back by
 * their `id`, updating a row that has it or inserting one.
 */
final readonly class TableRows
{
    public function __construct(private Connection $connection) {}

    /**
     * Every row of `$table`, with `$columns` only, in ID order.
     *
     * @param  list<string>  $columns
     * @return list<array<string, string|int|null>>
     */
    public function all(string $table, array $columns): array
    {
        $rows = $this->connection->fetchAll('SELECT ' . implode(', ', $columns) . ' FROM ' . $this->connection->table($table) . ' ORDER BY id');

        return array_map(static fn(array $row): array => self::only($row, $columns) ?? [], $rows);
    }

    /**
     * `$row` with exactly `$columns`, each a string, an integer, or null;
     * null when it lacks one or holds anything else.
     *
     * @param  array<mixed>  $row
     * @param  list<string>  $columns
     * @return array<string, string|int|null>|null
     */
    public static function only(array $row, array $columns): ?array
    {
        $values = [];

        foreach ($columns as $column) {
            if (! array_key_exists($column, $row)) {
                return null;
            }

            $value = $row[$column];

            if (is_float($value) && floor($value) === $value) {
                $value = (int) $value;
            }

            if ($value !== null && ! is_string($value) && ! is_int($value)) {
                return null;
            }

            $values[$column] = $value;
        }

        return is_string($values['id'] ?? null) ? $values : null;
    }

    /**
     * The rows a package lists under `$key` (none when it lists nothing).
     *
     * @param  array<mixed>  $data
     * @return list<array<mixed>>
     *
     * @throws PackageRefused `package_invalid` when it is not a list of rows
     */
    public static function listed(array $data, string $key): array
    {
        $list = $data[$key] ?? [];

        if (! is_array($list) || ! array_is_list($list)) {
            throw new PackageRefused('package_invalid');
        }

        return array_map(static fn(mixed $row): array => is_array($row) ? $row : throw new PackageRefused('package_invalid'), $list);
    }

    /**
     * Writes `$row` by its `id`; returns whether it was new.
     *
     * @param  array<string, string|int|null>  $row
     */
    public function upsert(string $table, array $row): bool
    {
        $name = $this->connection->table($table);
        $exists = $this->connection->fetchValue("SELECT COUNT(*) FROM {$name} WHERE id = :id", ['id' => $row['id']]);
        $columns = array_keys($row);

        if ((int) (is_numeric($exists) ? $exists : 0) > 0) {
            $assignments = implode(', ', array_map(static fn(string $column): string => "{$column} = :{$column}", array_diff($columns, ['id'])));
            $this->connection->execute("UPDATE {$name} SET {$assignments} WHERE id = :id", $row);

            return false;
        }

        $this->connection->execute("INSERT INTO {$name} (" . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')', $row);

        return true;
    }

    /**
     * Whether `$role` names a role here: a built-in one, or a custom role
     * by its UUID.
     */
    public function roleExists(string $role): bool
    {
        return Role::tryFrom($role) !== null || $this->idWhere('roles', 'id', $role) !== null;
    }

    /**
     * The ID of the row of `$table` whose `$column` is `$value`, if any.
     */
    public function idWhere(string $table, string $column, string $value): ?string
    {
        $id = $this->connection->fetchValue('SELECT id FROM ' . $this->connection->table($table) . " WHERE {$column} = :value", ['value' => $value]);

        return is_string($id) ? $id : null;
    }
}
