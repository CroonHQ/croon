<?php

declare(strict_types=1);

namespace Croon\Users;

use UnexpectedValueException;

/**
 * A person who signs in to the panel.
 */
final readonly class User
{
    /** Longest name or email: the longest indexed text that fits utf8mb4 on every MySQL version. */
    public const int MAXIMUM_TEXT_LENGTH = 191;

    /**
     * @param  string  $role  ID of a built-in role (`admin`) or of a custom one
     */
    public function __construct(
        public string $id,
        public string $email,
        public string $name,
        public string $role,
        public UserStatus $status,
        public ?string $lastSignInAt,
        public string $createdAt,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: self::text($row, 'id'),
            email: self::text($row, 'email'),
            name: self::text($row, 'name'),
            role: self::text($row, 'role'),
            status: UserStatus::from(self::text($row, 'status')),
            lastSignInAt: is_string($row['last_sign_in_at'] ?? null) ? $row['last_sign_in_at'] : null,
            createdAt: self::text($row, 'created_at'),
        );
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * @return array{id: string, email: string, name: string, role: string, status: string, lastSignInAt: string|null, createdAt: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'name' => $this->name,
            'role' => $this->role,
            'status' => $this->status->value,
            'lastSignInAt' => $this->lastSignInAt,
            'createdAt' => $this->createdAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        return is_string($value) ? $value : throw new UnexpectedValueException(sprintf('User row has no "%s".', $column));
    }
}
