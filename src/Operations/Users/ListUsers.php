<?php

declare(strict_types=1);

namespace Croon\Operations\Users;

use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Everyone who has or had access to the panel, deleted people aside, in
 * the order they joined, with their status, whether they are suspended
 * (`SignInLimit`), the expiry of their live link, and what deleting them
 * would hand over; and whether several people may sign in (`team`).
 */
final readonly class ListUsers extends UserOperation
{
    public function name(): string
    {
        return 'users.list';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists everyone who has or had access to the panel, deleted people aside, in the order they joined, with their status, whether they are `suspended` (without a `team`, only one admin signs in), the expiry of their live link, and what `users.delete` would hand over (`tokens`, `schedules`). API tokens are refused with `users_only`.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $context->personId();
        return ['users' => $this->users->list(), 'team' => $this->users->teamAllowed()];
    }
}
