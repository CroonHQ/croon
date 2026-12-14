<?php

declare(strict_types=1);

namespace Croon\Media;

use UnexpectedValueException;

/**
 * A virtual folder of the media library, inside another (`parentId`) or at
 * the top (null). It only files assets: moving one between folders never
 * changes its files or URLs.
 */
final readonly class AssetFolder
{
    public function __construct(
        public string $id,
        public ?string $parentId,
        public string $name,
        public string $createdBy,
        public string $updatedBy,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn(string $column): string => is_scalar($row[$column] ?? null)
            ? (string) $row[$column]
            : throw new UnexpectedValueException(sprintf('Asset folder row has no "%s".', $column));

        return new self(
            $text('id'),
            is_string($row['parent_id'] ?? null) ? $row['parent_id'] : null,
            $text('name'),
            $text('created_by'),
            $text('updated_by'),
            $text('created_at'),
            $text('updated_at'),
        );
    }

    /**
     * The same folder with another name or parent, changed by `$actorId` at `$now`.
     */
    public function with(string $name, ?string $parentId, string $actorId, string $now): self
    {
        return new self($this->id, $parentId, $name, $this->createdBy, $actorId, $this->createdAt, $now);
    }
}
