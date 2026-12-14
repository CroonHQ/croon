<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * Where an SQL dump continues: the tables it writes, the current one (by
 * its index among them), the primary key of the last row written of it (null before its
 * first row, when its statements come next), the bytes of the dump file
 * written so far, and whether the dump is complete. Continuing after a
 * key, rather than after a number of rows, keeps rows saved or deleted
 * between batches from being written twice or skipped.
 */
final readonly class DumpPosition
{
    /**
     * @param  list<scalar|null>|null  $after
     * @param  list<string>  $tables
     */
    public function __construct(
        public int $table = 0,
        public ?array $after = null,
        public int $bytes = 0,
        public bool $done = false,
        public array $tables = [],
    ) {}

    /**
     * @param  array<mixed>  $data  as `toArray()` wrote it, or anything else for a new dump
     */
    public static function fromArray(array $data): self
    {
        $number = static fn(string $key): int => is_int($data[$key] ?? null) && $data[$key] >= 0 ? $data[$key] : 0;
        $after = is_array($data['after'] ?? null) ? $data['after'] : null;

        return new self(
            $number('table'),
            $after === null ? null : array_values(array_map(static fn(mixed $value): string|int|float|bool|null => is_scalar($value) ? $value : null, $after)),
            $number('bytes'),
            ($data['done'] ?? null) === true,
            array_values(array_filter(is_array($data['tables'] ?? null) ? $data['tables'] : [], is_string(...))),
        );
    }

    /**
     * @return array{table: int, after: list<scalar|null>|null, bytes: int, done: bool, tables: list<string>}
     */
    public function toArray(): array
    {
        return ['table' => $this->table, 'after' => $this->after, 'bytes' => $this->bytes, 'done' => $this->done, 'tables' => $this->tables];
    }
}
