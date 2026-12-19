<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Auth\LoginThrottle;
use Croon\Auth\SessionStore;
use Croon\Operations\OperationThrottled;
use Croon\Operations\ResourceNotFound;
use Croon\Validation\ValidationFailed;

/**
 * Changes people make to their own account in Preferences: their name and
 * email, and their password. Changing the email or the password needs the
 * current password, whose guesses are throttled like sign-ins (per
 * person, see `LoginThrottle`): each is counted before it is checked, and
 * checked before the change's transaction (`confirmPassword()`), so
 * guesses made at once cannot all pass one check, and neither the count
 * nor its clearing is undone with a refused change. A new password ends
 * the person's other
 * sessions and revokes any invitation or reset link they still had.
 */
final readonly class PersonalAccount
{
    public function __construct(
        private UserRepository $users,
        private SessionStore $sessions,
        private UserLinks $links,
        private LoginThrottle $throttle,
    ) {}

    /**
     * Checks a guess of the person's current password, counting it before
     * it is checked. Call it before the change's transaction: the count
     * then stays when the guess is wrong, and is cleared when it is right
     * whatever becomes of the change.
     *
     * @throws ValidationFailed `currentPassword: required` or `incorrect`
     * @throws OperationThrottled when it is one guess too many
     */
    public function confirmPassword(string $userId, ?string $current): void
    {
        if ($current === null || $current === '') {
            throw new ValidationFailed(['currentPassword' => 'required']);
        }

        $key = LoginThrottle::accountKey($userId);
        $retryAfter = $this->throttle->attempt($key);

        if ($retryAfter > 0) {
            throw new OperationThrottled($retryAfter);
        }

        if (! $this->users->passwordMatches($userId, $current)) {
            throw new ValidationFailed(['currentPassword' => 'incorrect']);
        }

        $this->throttle->clear($key);
    }

    /**
     * Whether `$email` is another one than the person's, which is what
     * makes a change of profile need the current password.
     */
    public function changesEmail(string $userId, string $email): bool
    {
        return UserRepository::normalizeEmail($email) !== $this->users->find($userId)?->email;
    }

    /**
     * @param  bool  $passwordConfirmed  whether `confirmPassword()` passed for this change
     *
     * @throws ValidationFailed `email: taken`, or `currentPassword: required` for another email without it
     */
    public function updateProfile(string $userId, string $name, string $email, bool $passwordConfirmed): User
    {
        $user = $this->users->find($userId) ?? throw new ResourceNotFound(sprintf('User "%s" does not exist.', $userId));

        if (! $passwordConfirmed && $this->changesEmail($userId, $email)) {
            throw new ValidationFailed(['currentPassword' => 'required']);
        }

        $owner = $this->users->findByEmail($email);

        if ($owner !== null && $owner->id !== $userId) {
            throw new ValidationFailed(['email' => 'taken']);
        }

        $this->users->updateProfile($userId, $name, $email);

        return $this->users->find($userId) ?? $user;
    }

    /**
     * Sets the new password of a person whose current one
     * `confirmPassword()` passed.
     *
     * @param  string|null  $session  hash of the session that stays signed in
     */
    public function changePassword(string $userId, string $password, ?string $session): void
    {
        $this->users->setPassword($userId, $password);
        $this->sessions->endAll($userId, keep: $session);
        $this->links->revokeFor($userId);
    }
}
