<?php

declare(strict_types=1);

namespace Croon\Operations\Account;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationContext;
use Croon\Operations\PreparesAhead;
use Croon\Operations\Shape;
use Croon\Users\PasswordRules;
use Croon\Users\PersonalAccount;
use Croon\Validation\ValidationFailed;

/**
 * Changes the signed-in person's password: `currentPassword` must be
 * theirs (`incorrect` otherwise; wrong guesses are throttled like
 * sign-ins, 429 with `retryAfter`) and `password` follow the password
 * rules. Their other sessions end, this one stays, and any invitation or
 * reset link they had stops working. API tokens are refused (`users_only`).
 */
final readonly class ChangePassword implements PreparesAhead, ForPeople
{
    public function __construct(private PersonalAccount $account) {}

    public function name(): string
    {
        return 'password.update';
    }

    public function permission(): ?Permission
    {
        return null;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Changes the signed-in person\'s password; their other sessions end and any invitation or reset link stops working. API tokens are refused with `users_only`.',
            Shape::object([
                'currentPassword' => Shape::string('The current password; wrong guesses are throttled like sign-ins.'),
                'password' => Shape::string('The new password, 12 characters at least and 72 bytes at most.'),
            ]),
        );
    }

    public function parse(array $input): ChangePasswordInput
    {
        $current = $input['currentPassword'] ?? null;
        $password = $input['password'] ?? null;
        $errors = [];

        if (! is_string($current) || $current === '') {
            $errors['currentPassword'] = 'required';
        }

        $violation = PasswordRules::violation($password);

        if ($violation !== null) {
            $errors['password'] = $violation;
        }

        if ($errors !== [] || ! is_string($password)) {
            throw new ValidationFailed($errors);
        }

        return new ChangePasswordInput($current, $password);
    }

    /**
     * Checks the current password before the change's transaction, so a
     * wrong guess stays counted.
     */
    public function prepare(object $input, OperationContext $context): ChangePasswordInput
    {
        assert($input instanceof ChangePasswordInput);
        $this->account->confirmPassword($context->personId(), $input->current);

        return $input;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ChangePasswordInput);
        $this->account->changePassword($context->personId(), $input->password, $context->actor->session);

        return ['changed' => true];
    }
}
