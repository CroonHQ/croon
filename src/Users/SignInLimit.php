<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Database\SettingsTable;
use Croon\Extension\TeamAccess;
use Croon\Validation\ValidationFailed;

/**
 * Croon Community's one person: unless
 * a registered `TeamAccess` allows a team in this request, only one
 * administrator signs in (`soleAdministrator()`), and everyone else is
 * suspended. It is
 * asked on every request rather than stored, so it holds however people
 * reached the installation (Pro removed, a package, a restored backup), and
 * it ends as soon as Pro allows a team again. A suspended person keeps
 * their account and role; nobody gains access because Pro is missing.
 */
final readonly class SignInLimit
{
    /** The setting naming the administrator the installer created. */
    public const string OWNER_SETTING = 'installation.owner';

    /**
     * @param  list<TeamAccess>  $teamAccess
     */
    public function __construct(
        private UserRepository $users,
        private SettingsTable $settings,
        private array $teamAccess,
    ) {}

    /**
     * Whether several people may sign in in this request.
     */
    public function teamAllowed(): bool
    {
        if ($this->teamAccess === []) {
            return false;
        }

        foreach ($this->teamAccess as $access) {
            if (! $access->allowed()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The person who still signs in without a team: the administrator the
     * installer created (`OWNER_SETTING`) while they are an active
     * administrator, so whoever installs is never left out by older
     * accounts a package brought; otherwise the oldest active
     * administrator; null when there is none.
     */
    public function soleAdministrator(): ?User
    {
        $owner = $this->settings->read([self::OWNER_SETTING])[self::OWNER_SETTING] ?? null;
        $user = is_string($owner) ? $this->users->find($owner) : null;

        return $user !== null && $user->isActive() && $user->role === Role::Admin->value
            ? $user
            : $this->users->firstActive(Role::Admin->value);
    }

    /**
     * Whether `$user` may sign in once they can: always with a team;
     * without one, only the sole administrator, or an administrator who
     * accepts their invitation while no administrator is active.
     */
    public function admits(User $user): bool
    {
        if ($this->teamAllowed()) {
            return true;
        }

        $sole = $this->soleAdministrator();

        return $sole === null ? $user->role === Role::Admin->value : $sole->id === $user->id;
    }

    /**
     * Whether `$user`, active, may not sign in, act through an agent they
     * connected, or use the preview links they made, because only one
     * person may. Their API tokens and scheduled publications keep
     * working; someone invited or deactivated stays so.
     */
    public function suspends(User $user): bool
    {
        return $user->isActive() && ! $this->admits($user);
    }

    /**
     * Refuses a new API token or agent connection with any role but the
     * administrator's while there is no team: roles are Pro's, like the
     * people they are for. Tokens that have another role keep it.
     *
     * @throws ValidationFailed `role: pro_required`
     */
    public function checkRole(string $role): void
    {
        if ($role !== Role::Admin->value && ! $this->teamAllowed()) {
            throw new ValidationFailed(['role' => 'pro_required']);
        }
    }
}
