<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\ContentScope;
use Croon\Auth\Permission;
use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;

/**
 * Stores custom roles (`roles` table): their permissions as a JSON list of
 * names, and their content scope as the JSON of `ContentScope::toArray()`.
 */
final readonly class RoleRepository
{
    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    public function find(string $id): ?CustomRole
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('roles') . ' WHERE id = :id',
            ['id' => $id],
        )[0] ?? null;

        return $row === null ? null : CustomRole::fromRow($row);
    }

    /**
     * @return list<CustomRole> by name
     */
    public function all(): array
    {
        $roles = array_map(CustomRole::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('roles') . ' ORDER BY created_at, id',
        ));
        usort($roles, static fn(CustomRole $a, CustomRole $b): int => strnatcasecmp($a->name, $b->name));

        return $roles;
    }

    /**
     * @param  list<Permission>  $permissions
     */
    public function create(string $name, string $description, array $permissions, ContentScope $scope): CustomRole
    {
        $now = Timestamp::format($this->clock->now());
        $role = new CustomRole(Uuid::v7(), $name, $description, $permissions, $scope, $now, $now);

        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('roles')
            . ' (id, name, description, permissions, scope, created_at, updated_at)'
            . ' VALUES (:id, :name, :description, :permissions, :scope, :created_at, :updated_at)',
            ['id' => $role->id, 'created_at' => $now] + $this->columns($role),
        );

        return $role;
    }

    /**
     * @param  list<Permission>  $permissions
     */
    public function update(CustomRole $role, string $name, string $description, array $permissions, ContentScope $scope): CustomRole
    {
        $updated = new CustomRole($role->id, $name, $description, $permissions, $scope, $role->createdAt, Timestamp::format($this->clock->now()));

        $this->connection->execute(
            'UPDATE ' . $this->connection->table('roles')
            . ' SET name = :name, description = :description, permissions = :permissions, scope = :scope, updated_at = :updated_at'
            . ' WHERE id = :id',
            ['id' => $role->id] + $this->columns($updated),
        );

        return $updated;
    }

    public function delete(string $id): void
    {
        $this->connection->execute('DELETE FROM ' . $this->connection->table('roles') . ' WHERE id = :id', ['id' => $id]);
    }

    /**
     * @return array{name: string, description: string, permissions: string, scope: string, updated_at: string}
     */
    private function columns(CustomRole $role): array
    {
        return [
            'name' => $role->name,
            'description' => $role->description,
            'permissions' => json_encode(array_map(static fn(Permission $permission): string => $permission->value, $role->permissions), JSON_THROW_ON_ERROR),
            'scope' => json_encode($role->scope->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'updated_at' => $role->updatedAt,
        ];
    }
}
