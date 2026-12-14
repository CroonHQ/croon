<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * The text of a MySQL dump that any MySQL client or phpMyAdmin imports:
 * a header that sets the connection's character set and modes, each
 * table dropped and created again, its rows as multi-row INSERTs, and a
 * footer. Text is written as quoted literals with MySQL's backslash
 * escapes (the header turns `NO_BACKSLASH_ESCAPES` off so they are read
 * as such), numbers as numbers, and NULL as NULL.
 */
final readonly class SqlDumpWriter
{
    /**
     * The most bytes of rows one INSERT holds, well under MySQL's smallest
     * common `max_allowed_packet` (4 MB), so any server imports the dump.
     */
    public const int INSERT_BYTES = 1_000_000;

    public function header(string $version, string $createdAt, string $prefix): string
    {
        return "-- Croon {$version} database backup, made {$createdAt}\n"
            . "-- Tables with the prefix \"{$prefix}\". Import into an empty database, or one\n"
            . "-- whose tables with this prefix may be replaced.\n\n"
            . "SET NAMES utf8mb4;\n"
            . "SET FOREIGN_KEY_CHECKS = 0;\n"
            . "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n";
    }

    public function table(string $table, string $createStatement): string
    {
        return "\nDROP TABLE IF EXISTS " . self::identifier($table) . ";\n" . rtrim($createStatement, "; \n") . ";\n";
    }

    /**
     * INSERTs for `$rows` of `$table`, with the columns of the first row:
     * as many rows in each as fit `INSERT_BYTES` (a larger row goes alone).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function insert(string $table, array $rows): string
    {
        if ($rows === []) {
            return '';
        }

        $columns = array_keys($rows[0]);
        $start = 'INSERT INTO ' . self::identifier($table) . ' (' . implode(', ', array_map(self::identifier(...), $columns)) . ") VALUES\n";
        $statements = [];
        $values = [];
        $bytes = 0;

        foreach ($rows as $row) {
            $value = '(' . implode(', ', array_map(static fn(string $column): string => self::literal($row[$column] ?? null), $columns)) . ')';

            if ($values !== [] && $bytes + strlen($value) > self::INSERT_BYTES) {
                $statements[] = $start . implode(",\n", $values) . ";\n";
                [$values, $bytes] = [[], 0];
            }

            $values[] = $value;
            $bytes += strlen($value) + 2;
        }

        $statements[] = $start . implode(",\n", $values) . ";\n";

        return implode('', $statements);
    }

    public function footer(): string
    {
        return "\nSET FOREIGN_KEY_CHECKS = 1;\n";
    }

    public static function identifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public static function literal(mixed $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) ? var_export($value, true) : 'NULL',
            default => "'" . strtr(is_scalar($value) ? (string) $value : '', [
                '\\' => '\\\\',
                "'" => "\\'",
                "\0" => '\\0',
                "\n" => '\\n',
                "\r" => '\\r',
                "\x1A" => '\\Z',
            ]) . "'",
        };
    }
}
