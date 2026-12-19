<?php

declare(strict_types=1);

namespace Croon\Operations\Account;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationContext;
use Croon\Operations\PreparesAhead;
use Croon\Operations\Shape;
use Croon\Users\PersonalAccount;
use Croon\Users\User;
use Croon\Validation\Input;

/**
 * Changes the signed-in person's `name` and `email`, which no one else
 * may have (`email: taken`, without regard to case). A new email needs
 * `currentPassword` (`required`, `incorrect`; wrong guesses are throttled
 * like sign-ins). API tokens are refused (`users_only`).
 */
final readonly class UpdateProfile implements PreparesAhead, ForPeople
{
    public function __construct(private PersonalAccount $account) {}

    public function name(): string
    {
        return 'profile.update';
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
            'Changes the signed-in person\'s name and email, which no one else may have (`taken`). A new email needs `currentPassword`. API tokens are refused with `users_only`.',
            Shape::object([
                'name' => Shape::string('Name of the person.', maxLength: 191),
                'email' => Shape::string('Email address, unique across people without regard to case.', maxLength: 191),
                'currentPassword' => Shape::string('Current password; required only when the email changes.')->optional(),
            ]),
        );
    }

    public function parse(array $input): UpdateProfileInput
    {
        $reader = new Input($input);
        $name = $reader->text('name', User::MAXIMUM_TEXT_LENGTH);
        $email = $reader->email('email');
        $reader->validate();
        $current = $input['currentPassword'] ?? null;

        return new UpdateProfileInput($name, $email, is_string($current) ? $current : null);
    }

    /**
     * Checks the current password, which another email needs, before the
     * change's transaction, so a wrong guess stays counted.
     */
    public function prepare(object $input, OperationContext $context): UpdateProfileInput
    {
        assert($input instanceof UpdateProfileInput);

        if (! $this->account->changesEmail($context->personId(), $input->email)) {
            return $input;
        }

        $this->account->confirmPassword($context->personId(), $input->currentPassword);

        return new UpdateProfileInput($input->name, $input->email, $input->currentPassword, passwordConfirmed: true);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateProfileInput);

        return ['user' => $this->account->updateProfile($context->personId(), $input->name, $input->email, $input->passwordConfirmed)->toArray()];
    }
}
