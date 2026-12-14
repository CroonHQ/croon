<?php

declare(strict_types=1);

namespace Croon\Content;

use UnexpectedValueException;

/**
 * A credential for a site reading the Content API. It reads published
 * records of every model, and with `preview` their drafts too.
 */
final readonly class ContentToken
{
    public function __construct(
        public string $id,
        public string $name,
        public bool $preview,
        public string $createdBy,
        public string $createdAt,
        public ?string $lastUsedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null)
            ? $row[$column]
            : throw new UnexpectedValueException(sprintf('Content token row has no "%s".', $column));

        return new self(
            id: $text('id'),
            name: $text('name'),
            preview: (bool) filter_var($row['preview'] ?? false, FILTER_VALIDATE_BOOL),
            createdBy: $text('created_by'),
            createdAt: $text('created_at'),
            lastUsedAt: is_string($row['last_used_at'] ?? null) ? $row['last_used_at'] : null,
        );
    }

    /**
     * @return array{id: string, name: string, preview: bool, createdBy: string, createdAt: string, lastUsedAt: string|null}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'preview' => $this->preview,
            'createdBy' => $this->createdBy,
            'createdAt' => $this->createdAt,
            'lastUsedAt' => $this->lastUsedAt,
        ];
    }
}
