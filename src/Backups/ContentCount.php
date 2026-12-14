<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * How many models and records a backup, or this installation, holds.
 */
final readonly class ContentCount
{
    public function __construct(
        public int $models,
        public int $records,
    ) {}

    /**
     * The count `toArray()` wrote, or null for a backup made before it was kept.
     */
    public static function fromArray(mixed $data): ?self
    {
        $models = is_array($data) ? $data['models'] ?? null : null;
        $records = is_array($data) ? $data['records'] ?? null : null;

        return is_int($models) && is_int($records) ? new self($models, $records) : null;
    }

    /**
     * @return array{models: int, records: int}
     */
    public function toArray(): array
    {
        return ['models' => $this->models, 'records' => $this->records];
    }
}
