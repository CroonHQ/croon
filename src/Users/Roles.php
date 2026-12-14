<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\Access;

/**
 * Resolves the role IDs stored for people and API tokens: a built-in
 * role's value (`admin`, `developer`, `editor`) or a custom role's UUID.
 */
final readonly class Roles
{
    public function __construct(private RoleRepository $custom) {}

    /**
     * The form of a role ID, whether or not such a role exists.
     */
    public static function idPattern(): string
    {
        $builtIn = implode('|', array_map(static fn(Role $role): string => $role->value, Role::cases()));

        return "/^({$builtIn}|[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12})$/D";
    }

    /**
     * What the role allows, or null when no role has this ID.
     */
    public function access(string $id): ?Access
    {
        return Role::tryFrom($id)?->access() ?? $this->custom->find($id)?->access();
    }

    public function exists(string $id): bool
    {
        return $this->access($id) !== null;
    }
}
