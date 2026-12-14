<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\Access;
use Croon\Auth\ApiTokenRepository;
use Croon\Auth\ContentScope;
use Croon\Auth\Permission;
use Croon\Extension\RoleLanguages;
use Croon\OAuth\AgentConnections;
use Croon\Operations\OperationConflict;
use Croon\Operations\ResourceNotFound;
use Croon\Schema\Schema;
use Croon\Support\Clock;
use Croon\Validation\ValidationFailed;

/**
 * Lists the roles and changes custom ones. Names are unique without
 * regard to case, built-in names included; scopes name models the project
 * has; a new list of languages passes the registered `RoleLanguages`
 * checks (Pro's), and without any, a role's languages can only be kept or
 * lifted; and a role that people, API tokens, or agents connected by
 * signing in use is never deleted, so nobody is left without one. Such
 * agents act as tokens, and are counted with them.
 */
final readonly class RoleAdministration
{
    /**
     * @param  list<RoleLanguages>  $languages  the checks of a new list of languages
     */
    public function __construct(
        private RoleRepository $roles,
        private UserRepository $users,
        private ApiTokenRepository $tokens,
        private AgentConnections $connections,
        private Clock $clock,
        private array $languages,
    ) {}

    /**
     * Whether a role may get a new list of languages: only while a check
     * of them is registered (Croon Pro's).
     */
    public function languagesEditable(): bool
    {
        return $this->languages !== [];
    }

    /**
     * The built-in roles, then the custom ones by name, each with how many
     * people and tokens use it and whether `$viewer` may hand it out. Scopes
     * leave out models and languages the project no longer has.
     *
     * @return list<array<string, mixed>>
     */
    public function list(Schema $schema, Access $viewer): array
    {
        $viewer = $viewer->within($schema);
        $people = $this->users->countByRole();
        $tokens = $this->tokensByRole();
        $list = [];

        foreach (Role::cases() as $role) {
            $list[] = self::describe($role->value, $role->label(), $role->description(), true, $role->access(), $viewer) + [
                'people' => $people[$role->value] ?? 0,
                'tokens' => $tokens[$role->value] ?? 0,
            ];
        }

        foreach ($this->roles->all() as $role) {
            $access = $role->access()->within($schema);
            $list[] = self::describe($role->id, $role->name, $role->description, false, $access, $viewer) + [
                'people' => $people[$role->id] ?? 0,
                'tokens' => $tokens[$role->id] ?? 0,
            ];
        }

        return $list;
    }

    /**
     * @param  list<Permission>  $permissions
     *
     * @throws ValidationFailed
     */
    public function create(string $name, string $description, array $permissions, ContentScope $scope, Schema $schema): CustomRole
    {
        $this->check(null, $name, $permissions, $scope, $schema);

        return $this->roles->create($name, $description, $permissions, $scope);
    }

    /**
     * @param  list<Permission>  $permissions
     *
     * @throws ResourceNotFound
     * @throws ValidationFailed
     */
    public function update(string $id, string $name, string $description, array $permissions, ContentScope $scope, Schema $schema): CustomRole
    {
        $role = $this->find($id);
        $this->check($role, $name, $permissions, $scope, $schema);

        return $this->roles->update($role, $name, $description, $permissions, $scope);
    }

    /**
     * @throws ResourceNotFound
     * @throws OperationConflict `in_use`
     */
    public function delete(string $id): void
    {
        $role = $this->find($id);

        if (($this->users->countByRole()[$role->id] ?? 0) > 0 || ($this->tokensByRole()[$role->id] ?? 0) > 0) {
            throw new OperationConflict('in_use');
        }

        $this->roles->delete($role->id);
    }

    /**
     * @return array<string, mixed>
     */
    public function describeCustom(CustomRole $role, Schema $schema, Access $viewer): array
    {
        return self::describe($role->id, $role->name, $role->description, false, $role->access()->within($schema), $viewer->within($schema));
    }

    /**
     * @throws ResourceNotFound for built-in roles too, which never change
     */
    private function find(string $id): CustomRole
    {
        return $this->roles->find($id) ?? throw new ResourceNotFound(sprintf('Custom role "%s" does not exist.', $id));
    }

    /**
     * @param  list<Permission>  $permissions
     *
     * @throws ValidationFailed `name: taken`, `scope.models: unknown` (a model the project lacks, or a form, which `scope.forms` names), `scope.forms: unknown` (likewise, for forms), `scope.locales: required`, `pro_required`, or a `RoleLanguages` check's code
     */
    private function check(?CustomRole $current, string $name, array $permissions, ContentScope $scope, Schema $schema): void
    {
        $errors = [];
        $taken = array_map(static fn(Role $role): string => mb_strtolower($role->label()), Role::cases());

        foreach ($this->roles->all() as $other) {
            if ($other->id !== $current?->id) {
                $taken[] = mb_strtolower($other->name);
            }
        }

        if (in_array(mb_strtolower($name), $taken, true)) {
            $errors['name'] = 'taken';
        }

        if (in_array(Permission::ManageContent, $permissions, true)) {
            $known = $scope->within($schema);

            if ($scope->models !== null && count($known->models ?? []) !== count($scope->models)) {
                $errors['scope.models'] = 'unknown';
            }

            $locales = $scope->locales === null ? null : $this->refuseLanguages($current, $scope->locales, $schema);

            if ($locales !== null) {
                $errors['scope.locales'] = $locales;
            }
        }

        if (in_array(Permission::ManageForms, $permissions, true) && $scope->forms !== null && count($scope->within($schema)->forms ?? []) !== count($scope->forms)) {
            $errors['scope.forms'] = 'unknown';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
    }

    /**
     * Why the role may not be limited to `$locales`, or null when it may.
     * The languages it already has are always kept, as they are stored or
     * as they are shown (without those the project no longer has), with no
     * check; a new list needs a registered check, and passes every one.
     *
     * @param  list<string>  $locales
     */
    private function refuseLanguages(?CustomRole $current, array $locales, Schema $schema): ?string
    {
        // RoleInput refuses an empty list first; this keeps the checks' list non-empty.
        if ($locales === []) {
            return 'required';
        }

        if ($current !== null && $current->scope->locales !== null) {
            foreach ([$current->scope->locales, $current->scope->within($schema)->locales ?? []] as $kept) {
                if (self::sameSet($locales, $kept)) {
                    return null;
                }
            }
        }

        if ($this->languages === []) {
            return 'pro_required';
        }

        foreach ($this->languages as $check) {
            $error = $check->check($locales, $schema->localeCodes());

            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function sameSet(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return array_values(array_unique($a)) === array_values(array_unique($b));
    }

    /**
     * @return array{id: string, name: string, description: string, builtIn: bool, permissions: list<string>, scope: array{models: list<array{modelId: string, actions: list<string>}>|null, locales: list<string>|null}, grantable: bool}
     */
    private static function describe(string $id, string $name, string $description, bool $builtIn, Access $access, Access $viewer): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'description' => $description,
            'builtIn' => $builtIn,
            'permissions' => $access->permissionNames(),
            'scope' => $access->scope->toArray(),
            'grantable' => $viewer->includes($access),
        ];
    }

    /**
     * How many API tokens and connected agents work with each role.
     *
     * @return array<string, int>
     */
    private function tokensByRole(): array
    {
        $counts = $this->tokens->countByRole();

        foreach ($this->connections->countByRole($this->clock->now()) as $role => $connections) {
            $counts[$role] = ($counts[$role] ?? 0) + $connections;
        }

        return $counts;
    }
}
