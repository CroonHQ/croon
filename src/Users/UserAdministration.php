<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\Actor;
use Croon\Auth\SessionStore;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Validation\ValidationFailed;

/**
 * What admins do with people: invite them, issue invitation and password
 * reset links, change their role, deactivate or reactivate them, and
 * delete them. Deleting erases the person but not their ID, so their
 * work stays theirs, anonymously; once deleted, they are unknown here.
 * There is always at least one active admin, and admins never deactivate
 * or delete themselves.
 *
 * Links are returned for the admin to pass on however they like. A reset
 * a person asks for themselves goes through `resetLink()` too, and is
 * emailed (`PasswordResets`).
 */
final readonly class UserAdministration
{
    public function __construct(
        private UserRepository $users,
        private UserLinks $links,
        private SessionStore $sessions,
        private Roles $roles,
        private PersonDeletion $deletion,
        private SignInLimit $limit,
    ) {}

    /**
     * Everyone but deleted people, in the order they joined, with their
     * live link, if any, whether the `SignInLimit` suspends them, and how
     * many tokens and planned publications would need handing over if
     * they were deleted.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $links = $this->links->pending();
        $handovers = $this->deletion->handovers();

        return array_map(
            fn(User $user): array => $user->toArray()
                + ['suspended' => $this->limit->suspends($user)]
                + ['link' => isset($links[$user->id]) ? $links[$user->id]->toArray() : null]
                + ($handovers[$user->id] ?? ['tokens' => 0, 'schedules' => 0]),
            $this->users->all(),
        );
    }

    /**
     * Whether several people may sign in in this request (`SignInLimit`).
     */
    public function teamAllowed(): bool
    {
        return $this->limit->teamAllowed();
    }

    /**
     * The person with this ID, unless they were deleted.
     *
     * @throws ResourceNotFound
     */
    public function person(string $id): User
    {
        return $this->user($id);
    }

    /**
     * Adds an invited person and issues their invitation link.
     *
     * @return array{0: User, 1: string, 2: UserLink} the person, the link's secret, and the link
     *
     * @throws ValidationFailed `email: taken`, `role: unknown`
     */
    public function invite(string $email, string $name, string $role): array
    {
        $errors = [];

        if ($this->users->findByEmail($email) !== null) {
            $errors['email'] = 'taken';
        }

        if (! $this->roles->exists($role)) {
            $errors['role'] = 'unknown';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        $user = $this->users->invite($email, $name, $role);
        [$secret, $link] = $this->links->issue($user->id, LinkPurpose::Invitation);

        return [$user, $secret, $link];
    }

    /**
     * A new invitation link for someone who has not accepted yet; the
     * previous link stops working.
     *
     * @return array{0: User, 1: string, 2: UserLink} the person, the link's secret, and the link
     *
     * @throws OperationConflict `not_invited`
     */
    public function reinvite(string $id): array
    {
        $user = $this->user($id);

        if ($user->status !== UserStatus::Invited) {
            throw new OperationConflict('not_invited');
        }

        return [$user, ...$this->links->issue($user->id, LinkPurpose::Invitation)];
    }

    /**
     * A link for an active person to choose a new password.
     *
     * @return array{0: User, 1: string, 2: UserLink} the person, the link's secret, and the link
     *
     * @throws OperationConflict `invited`, `deactivated`
     */
    public function resetLink(string $id): array
    {
        $user = $this->user($id);

        if (! $user->isActive()) {
            throw new OperationConflict($user->status->value);
        }

        return [$user, ...$this->links->issue($user->id, LinkPurpose::PasswordReset)];
    }

    /**
     * Gives a person another role, from their next request on.
     *
     * @throws ValidationFailed `role: unknown`
     * @throws OperationConflict `last_admin`
     */
    public function changeRole(string $id, string $role): User
    {
        $user = $this->user($id);

        if (! $this->roles->exists($role)) {
            throw new ValidationFailed(['role' => 'unknown']);
        }

        if ($role !== Role::Admin->value) {
            $this->keepAnAdmin($user);
        }

        $this->users->setRole($user->id, $role);

        return $this->user($id);
    }

    /**
     * Stops a person from signing in: their sessions end at once, their
     * link stops working, and their API tokens stop working while they
     * stay deactivated.
     *
     * @throws OperationDenied `own_account`
     * @throws OperationConflict `last_admin`
     */
    public function deactivate(string $id, Actor $by): User
    {
        $user = $this->user($id);

        if ($user->id === $by->id) {
            throw new OperationDenied('own_account');
        }

        $this->keepAnAdmin($user);
        $this->users->setStatus($user->id, UserStatus::Deactivated);
        $this->sessions->endAll($user->id);
        $this->links->revokeFor($user->id);

        return $this->user($id);
    }

    /**
     * Lets a deactivated person back in: active again if they had accepted
     * their invitation, or else invited, to be sent a new invitation link.
     */
    public function reactivate(string $id): User
    {
        $user = $this->user($id);

        if ($user->status === UserStatus::Deactivated) {
            $this->users->setStatus($user->id, $this->users->hasPassword($user->id) ? UserStatus::Active : UserStatus::Invited);
        }

        return $this->user($id);
    }

    /**
     * Erases a person for good (see `PersonDeletion`): their tokens and
     * planned publications go to `$heir`, an active person, or else the
     * tokens are revoked.
     *
     * @throws OperationDenied `own_account`
     * @throws ValidationFailed `transferTo: unknown` when the heir does not exist, `transferTo: inactive` when they are not active or are the person deleted
     * @throws OperationConflict `last_admin`
     */
    public function delete(string $id, ?string $heir, Actor $by): void
    {
        $user = $this->user($id);

        if ($user->id === $by->id) {
            throw new OperationDenied('own_account');
        }

        $this->keepAnAdmin($user);

        if ($heir !== null) {
            $taker = $this->users->find($heir);

            if ($taker === null || $taker->status === UserStatus::Deleted) {
                throw new ValidationFailed(['transferTo' => 'unknown']);
            }

            if (! $taker->isActive() || $taker->id === $user->id) {
                throw new ValidationFailed(['transferTo' => 'inactive']);
            }
        }

        $this->sessions->endAll($user->id);
        $this->links->revokeFor($user->id);
        $this->deletion->clear($user, $heir);
        $this->users->erase($user->id);
    }

    /**
     * @throws ResourceNotFound also for a deleted person
     */
    private function user(string $id): User
    {
        $user = $this->users->find($id);

        return $user !== null && $user->status !== UserStatus::Deleted
            ? $user
            : throw new ResourceNotFound(sprintf('User "%s" does not exist.', $id));
    }

    /**
     * Refuses to take away the admin role of the last active admin. Runs in
     * the operation's transaction.
     *
     * @throws OperationConflict `last_admin`
     */
    private function keepAnAdmin(User $user): void
    {
        // Two admins demoting each other at once must not leave none: the
        // admins stay locked, and the person is read again, until the change is saved.
        $this->users->lockActive(Role::Admin->value);
        $current = $this->user($user->id);

        if ($current->isActive() && $current->role === Role::Admin->value && $this->users->countActive(Role::Admin->value) <= 1) {
            throw new OperationConflict('last_admin');
        }
    }
}
