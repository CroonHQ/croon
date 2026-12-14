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
 * current password, whose wrong guesses are throttled like sign-ins (per
 * person, see `LoginThrottle`). A new password ends the person's other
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
     * @throws ValidationFailed `email: taken`, `currentPassword: required` or `incorrect`
     * @throws OperationThrottled
     */
    public function updateProfile(string $userId, string $name, string $email, ?string $currentPassword): User
    {
        $user = $this->users->find($userId) ?? throw new ResourceNotFound(sprintf('User "%s" does not exist.', $userId));

        if (UserRepository::normalizeEmail($email) !== $user->email) {
            $this->verify($userId, $currentPassword);
        }

        $owner = $this->users->findByEmail($email);

        if ($owner !== null && $owner->id !== $userId) {
            throw new ValidationFailed(['email' => 'taken']);
        }

        $this->users->updateProfile($userId, $name, $email);

        return $this->users->find($userId) ?? $user;
    }

    /**
     * @param  string|null  $session  hash of the session that stays signed in
     *
     * @throws ValidationFailed `currentPassword: incorrect`
     * @throws OperationThrottled
     */
    public function changePassword(string $userId, string $current, string $password, ?string $session): void
    {
        $this->verify($userId, $current);
        $this->users->setPassword($userId, $password);
        $this->sessions->endAll($userId, keep: $session);
        $this->links->revokeFor($userId);
    }

    /**
     * Counts a wrong current password toward the person's throttle. Called
     * once the refused change rolled back, so the count stays.
     */
    public function recordWrongPassword(string $userId): void
    {
        $this->throttle->recordFailure(LoginThrottle::accountKey($userId));
    }

    /**
     * @throws ValidationFailed `currentPassword: required` or `incorrect`
     * @throws OperationThrottled
     */
    private function verify(string $userId, ?string $current): void
    {
        $key = LoginThrottle::accountKey($userId);
        $retryAfter = $this->throttle->retryAfter($key);

        if ($retryAfter > 0) {
            throw new OperationThrottled($retryAfter);
        }

        if ($current === null || $current === '') {
            throw new ValidationFailed(['currentPassword' => 'required']);
        }

        if (! $this->users->passwordMatches($userId, $current)) {
            throw new ValidationFailed(['currentPassword' => 'incorrect']);
        }

        $this->throttle->clear($key);
    }
}
