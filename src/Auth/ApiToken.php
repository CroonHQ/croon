<?php

declare(strict_types=1);

namespace Croon\Auth;

use UnexpectedValueException;

/**
 * A credential for an agent or an integration. It acts with its own role
 * (built-in or custom), never above the current role of the person who
 * created it, and can be limited to reading.
 */
final readonly class ApiToken
{
    public function __construct(
        public string $id,
        public string $name,
        public string $role,
        public bool $readOnly,
        public DestructiveCalls $destructive,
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
            : throw new UnexpectedValueException(sprintf('API token row has no "%s".', $column));

        return new self(
            id: $text('id'),
            name: $text('name'),
            role: $text('role'),
            readOnly: (bool) filter_var($row['read_only'] ?? false, FILTER_VALIDATE_BOOL),
            destructive: DestructiveCalls::tryFrom($text('destructive'))
                ?? throw new UnexpectedValueException('API token row has an unknown "destructive".'),
            createdBy: $text('created_by'),
            createdAt: $text('created_at'),
            lastUsedAt: is_string($row['last_used_at'] ?? null) ? $row['last_used_at'] : null,
        );
    }

    /**
     * @return array{id: string, name: string, role: string, readOnly: bool, destructive: string, createdBy: string, createdAt: string, lastUsedAt: string|null}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'role' => $this->role,
            'readOnly' => $this->readOnly,
            'destructive' => $this->destructive->value,
            'createdBy' => $this->createdBy,
            'createdAt' => $this->createdAt,
            'lastUsedAt' => $this->lastUsedAt,
        ];
    }
}
