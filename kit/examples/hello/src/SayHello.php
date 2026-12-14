<?php

declare(strict_types=1);

namespace Acme\Hello;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use DateTimeInterface;

/**
 * `hello.say`: answers who called and when, the way every operation is
 * run, for the panel and for agents alike, with Croon's permissions,
 * validation, and operation log.
 */
final readonly class SayHello implements Operation
{
    public function name(): string
    {
        return 'hello.say';
    }

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description('Says hello to whoever calls, with the time it answered.', Shape::none());
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    /**
     * @return array{name: string, answeredAt: string}
     */
    public function execute(object $input, OperationContext $context): array
    {
        return [
            'name' => $context->actor->name,
            'answeredAt' => $context->now->format(DateTimeInterface::ATOM),
        ];
    }
}
