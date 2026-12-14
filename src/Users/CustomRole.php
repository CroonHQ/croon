<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\Access;
use Croon\Auth\ContentScope;
use Croon\Auth\Permission;
use UnexpectedValueException;

/**
 * A role an admin made for narrower access than the built-in ones: some
 * permissions, and with content, the models, actions, and languages it
 * reaches. Stored in the database, not in schema files: who may do what is
 * a matter of each installation's people, not of its structure.
 */
final readonly class CustomRole
{
    /**
     * @param  list<Permission>  $permissions  never `users.manage` nor `project.manage`
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $description,
        public array $permissions,
        public ContentScope $scope,
        public string $createdAt,
        public string $updatedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null)
            ? $row[$column]
            : throw new UnexpectedValueException(sprintf('Role row has no "%s".', $column));
        $permissions = json_decode($text('permissions'), true);
        $permissions = array_values(array_filter(array_map(
            static fn(mixed $name): ?Permission => is_string($name) ? Permission::tryFrom($name) : null,
            is_array($permissions) ? $permissions : [],
        ), static fn(?Permission $permission): bool => $permission?->grantableByCustomRoles() === true));

        return new self(
            id: $text('id'),
            name: $text('name'),
            description: $text('description'),
            permissions: $permissions,
            scope: ContentScope::fromArray(json_decode($text('scope'), true)),
            createdAt: $text('created_at'),
            updatedAt: $text('updated_at'),
        );
    }

    public function access(): Access
    {
        return new Access($this->permissions, $this->scope);
    }
}
