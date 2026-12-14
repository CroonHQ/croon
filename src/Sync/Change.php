<?php

declare(strict_types=1);

namespace Croon\Sync;

use Croon\Content\RecordChangeKind;
use UnexpectedValueException;

/**
 * One row of the change log: which record changed, how, and where it stands
 * in the log.
 */
final readonly class Change
{
    public function __construct(
        public int $position,
        public string $recordId,
        public string $modelId,
        public RecordChangeKind $kind,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $kind = RecordChangeKind::tryFrom(is_string($row['kind'] ?? null) ? $row['kind'] : '');

        if (! is_numeric($row['position'] ?? null) || ! is_string($row['record_id'] ?? null) || ! is_string($row['model_id'] ?? null) || $kind === null) {
            throw new UnexpectedValueException('Malformed change log row.');
        }

        return new self((int) $row['position'], $row['record_id'], $row['model_id'], $kind);
    }
}
