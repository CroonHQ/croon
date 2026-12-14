<?php

declare(strict_types=1);

namespace Croon\Operations\Account;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationContext;
use Croon\Operations\RecordsRejection;
use Croon\Operations\Shape;
use Croon\Users\PersonalAccount;
use Croon\Users\User;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Changes the signed-in person's `name` and `email`, which no one else
 * may have (`email: taken`, without regard to case). A new email needs
 * `currentPassword` (`required`, `incorrect`; wrong guesses are throttled
 * like sign-ins). API tokens are refused (`users_only`).
 */
final readonly class UpdateProfile implements RecordsRejection, ForPeople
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

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateProfileInput);

        return ['user' => $this->account->updateProfile($context->personId(), $input->name, $input->email, $input->currentPassword)->toArray()];
    }

    public function rejected(object $input, OperationContext $context, ValidationFailed $exception): void
    {
        if (($exception->errors['currentPassword'] ?? null) === 'incorrect') {
            $this->account->recordWrongPassword($context->personId());
        }
    }
}
