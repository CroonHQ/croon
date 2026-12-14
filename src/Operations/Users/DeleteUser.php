<?php

declare(strict_types=1);

namespace Croon\Operations\Users;

use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Users\User;
use Croon\Validation\Input;

/**
 * Erases a person (`id`) for good: what they did stays theirs,
 * anonymously, and what still runs in their name goes to `transferTo`
 * or ends. The same people are refused as by `users.deactivate`.
 */
final readonly class DeleteUser extends UserOperation implements Destructive
{
    public function name(): string
    {
        return 'users.delete';
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes a person for good: their name and email are erased, their history stays under their ID, and their sessions and agent connections end. Their tokens and planned publications go to `transferTo`, an active person; without it, the tokens are revoked. You cannot delete yourself (`own_account`) nor the last active admin (`last_admin`). API tokens are refused with `users_only`.',
            Shape::object([
                'id' => Shape::uuid('ID of the person.'),
                'transferTo' => Shape::uuid('ID of the active person who takes over their tokens and planned publications. Leave it out to revoke the tokens.')->optional(),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof DeleteUserInput);
        $user = $this->users->person($input->id);

        return sprintf('delete the person “%s” for good', self::label($user));
    }

    public function parse(array $input): DeleteUserInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $transferTo = $reader->uuid('transferTo', required: false);
        $reader->validate();

        return new DeleteUserInput((string) $id, $transferTo);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof DeleteUserInput);
        $context->personId();
        $this->users->delete($input->id, $input->transferTo, $context->actor);

        return ['deleted' => $input->id];
    }

    private static function label(User $user): string
    {
        return $user->name === '' ? $user->email : $user->name;
    }
}
