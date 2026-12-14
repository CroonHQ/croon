<?php

declare(strict_types=1);

namespace Croon\Auth;

use Croon\Schema\Schema;

/**
 * What an actor may do: the permissions of its role and, with the content
 * or the forms permission, the content or the forms it reaches. Built from the role on every request,
 * so a role change applies to the next one.
 */
final readonly class Access
{
    /**
     * @param  list<Permission>  $permissions
     */
    public function __construct(
        public array $permissions,
        public ContentScope $scope,
    ) {}

    /**
     * No permission at all, for a role that no longer resolves.
     */
    public static function none(): self
    {
        return new self([], ContentScope::everything());
    }

    public function permits(Permission $permission): bool
    {
        return in_array($permission, $this->permissions, true);
    }

    /**
     * Whether it reaches every model and language with every action, as
     * content tokens and built-in roles do.
     */
    public function reachesAllContent(): bool
    {
        return $this->permits(Permission::ManageContent) && $this->scope->reachesAllContent();
    }

    /**
     * Whether it reaches the submissions of every form with every action,
     * as built-in roles with the forms permission do.
     */
    public function reachesAllForms(): bool
    {
        return $this->permits(Permission::ManageForms) && $this->scope->reachesAllForms();
    }

    /**
     * Whether this access covers all of `$other`, so it may hand it out (to
     * an API token, for example): every permission; with the content
     * permission, every model, action, and language; and with the forms
     * permission, every form and action.
     */
    public function includes(self $other): bool
    {
        foreach ($other->permissions as $permission) {
            if (! $this->permits($permission)) {
                return false;
            }
        }

        return (! $other->permits(Permission::ManageContent) || $this->scope->includesContent($other->scope))
            && (! $other->permits(Permission::ManageForms) || $this->scope->includesForms($other->scope));
    }

    /**
     * What both allow: the permissions they share and the content both reach.
     */
    public function intersect(self $other): self
    {
        return new self(
            array_values(array_filter($this->permissions, $other->permits(...))),
            $this->scope->intersect($other->scope),
        );
    }

    /**
     * The same access without the models and languages `$schema` no longer
     * has, so two accesses compare by what the project has today.
     */
    public function within(Schema $schema): self
    {
        return new self($this->permissions, $this->scope->within($schema));
    }

    /**
     * @return list<string>
     */
    public function permissionNames(): array
    {
        return array_map(static fn(Permission $permission): string => $permission->value, $this->permissions);
    }
}
