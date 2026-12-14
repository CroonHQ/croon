<?php

declare(strict_types=1);

namespace Acme\Icons\Operations;

use Acme\Icons\Icons;
use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * `icons.list`: every icon of the set. Anyone signed in may read them, as
 * editors pick one in an icon field.
 */
final readonly class ListIcons implements Operation
{
    public function name(): string
    {
        return 'icons.list';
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
        return new Description('Lists the icons of the site’s set, by name, with their markup.', Shape::none());
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return ['icons' => (new Icons($context->services()->connection()))->all()];
    }
}
