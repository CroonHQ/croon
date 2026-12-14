<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Auth\Access;
use Croon\Auth\Actor;
use Croon\Operations\OperationConflict;
use Croon\Operations\Roles\RoleInput;
use Croon\Schema\LiveSchema;
use Croon\Users\LinkPurpose;
use Croon\Users\RoleAdministration;
use Croon\Users\SignInLimit;
use Croon\Users\User;
use Croon\Users\UserAdministration;
use Croon\Users\UserLink;

/**
 * The installation's `People`, over its own administration of people and
 * roles, for Croon Pro's team operations.
 */
final readonly class InstallationPeople implements People
{
    public function __construct(
        private UserAdministration $users,
        private RoleAdministration $roles,
        private LiveSchema $schema,
        private SignInLimit $limit,
    ) {}

    public function invite(string $email, string $name, string $role): array
    {
        $this->requireTeam();

        return self::withLink(...$this->users->invite($email, $name, $role));
    }

    public function reinvite(string $id): array
    {
        $this->requireTeam();

        return self::withLink(...$this->users->reinvite($id));
    }

    public function resetLink(string $id): array
    {
        $this->requireTeam();

        return self::withLink(...$this->users->resetLink($id));
    }

    public function changeRole(string $id, string $role): array
    {
        $this->requireTeam();

        return ['user' => $this->users->changeRole($id, $role)->toArray()];
    }

    public function deactivate(string $id, Actor $by): array
    {
        return ['user' => $this->users->deactivate($id, $by)->toArray()];
    }

    public function reactivate(string $id): array
    {
        $this->requireTeam();

        return ['user' => $this->users->reactivate($id)->toArray()];
    }

    public function createRole(RoleInput $input, Access $viewer): array
    {
        $this->requireTeam();
        $schema = $this->schema->load();
        $role = $this->roles->create($input->name, $input->description, $input->permissions, $input->scope, $schema);

        return ['role' => $this->roles->describeCustom($role, $schema, $viewer)];
    }

    public function updateRole(RoleInput $input, Access $viewer): array
    {
        $this->requireTeam();
        $schema = $this->schema->load();
        $role = $this->roles->update((string) $input->id, $input->name, $input->description, $input->permissions, $input->scope, $schema);

        return ['role' => $this->roles->describeCustom($role, $schema, $viewer)];
    }

    public function deleteRole(string $id): void
    {
        $this->roles->delete($id);
    }

    /**
     * @throws OperationConflict `team_required`
     */
    private function requireTeam(): void
    {
        if (! $this->limit->teamAllowed()) {
            throw new OperationConflict('team_required');
        }
    }

    /**
     * The person, and the link issued for them with its `secret`, once,
     * and the `path` to open it at, from the installation's URL.
     *
     * @return array{user: array<string, mixed>, link: array<string, mixed>}
     */
    private static function withLink(User $user, string $secret, UserLink $link): array
    {
        $page = $link->purpose === LinkPurpose::Invitation ? 'invite' : 'reset';

        return ['user' => $user->toArray(), 'link' => $link->toArray() + ['secret' => $secret, 'path' => "/admin/{$page}/{$secret}"]];
    }
}
