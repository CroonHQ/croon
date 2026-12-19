<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\SessionStore;
use Croon\OAuth\AgentConnections;
use Croon\Validation\ValidationFailed;

/**
 * What a person does with the one-time link an admin gave them, without
 * signing in: accept an invitation (choosing their name and password) or
 * choose a new password, which ends every session they had and every agent
 * they connected. A link works
 * once and only for the account state it was issued for.
 */
final readonly class AccountLinks
{
    public function __construct(
        private UserRepository $users,
        private UserLinks $links,
        private SessionStore $sessions,
        private AgentConnections $agents,
    ) {}

    /**
     * The live link with this secret and its person, or null.
     *
     * @return array{0: UserLink, 1: User}|null
     */
    public function find(string $secret): ?array
    {
        $link = $this->links->find($secret);
        $user = $link === null ? null : $this->users->find($link->userId);
        $expected = $link?->purpose === LinkPurpose::Invitation ? UserStatus::Invited : UserStatus::Active;

        return $link === null || $user?->status !== $expected ? null : [$link, $user];
    }

    /**
     * Uses the link: sets the person's password (and, accepting an
     * invitation, their name) and returns them, active, or null when the
     * link no longer works. The link is used up before anything changes,
     * so only one of two requests racing with it gets through; call it in
     * a transaction.
     *
     * @throws ValidationFailed `name` and `password` codes
     */
    public function accept(string $secret, mixed $name, mixed $password): ?User
    {
        $found = $this->find($secret);

        if ($found === null) {
            return null;
        }

        [$link, $user] = $found;
        $errors = [];
        $name = is_string($name) ? trim($name) : '';
        $passwordError = PasswordRules::violation($password);

        if ($link->purpose === LinkPurpose::Invitation && $name === '') {
            $errors['name'] = 'required';
        } elseif (mb_strlen($name) > User::MAXIMUM_TEXT_LENGTH) {
            $errors['name'] = 'too_long';
        }

        if ($passwordError !== null) {
            $errors['password'] = $passwordError;
        }

        if ($errors !== [] || ! is_string($password)) {
            throw new ValidationFailed($errors);
        }

        // Another request may have used the link since it was read.
        if (! $this->links->consume($secret)) {
            return null;
        }

        if ($link->purpose === LinkPurpose::Invitation) {
            $this->users->activate($user->id, $name, $password);
        } else {
            $this->users->setPassword($user->id, $password);
            $this->sessions->endAll($user->id);
            $this->agents->revokeFor($user->id);
        }

        return $this->users->find($user->id);
    }
}
