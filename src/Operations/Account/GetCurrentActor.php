<?php

declare(strict_types=1);

namespace Croon\Operations\Account;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Who is calling and what they may do. The panel uses it to check the
 * session and to show only what the actor can use.
 */
final readonly class GetCurrentActor implements Operation
{
    public function name(): string
    {
        return 'me.get';
    }

    public function permission(): ?Permission
    {
        return null;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Returns who is calling (a person or an API token) and the access they have: permissions, content scope, and role.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return $context->actor->toArray();
    }
}
