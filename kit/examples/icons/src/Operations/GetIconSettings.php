<?php

declare(strict_types=1);

namespace Acme\Icons\Operations;

use Acme\Icons\IconSettings;
use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * `icons.settings.get`: the set's settings, which the panel reads wherever
 * it shows icons.
 */
final readonly class GetIconSettings implements Operation
{
    public function name(): string
    {
        return 'icons.settings.get';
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
        return new Description('Returns the settings of the site’s icon set.', Shape::none());
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return IconSettings::read($context->services()->settings('icons'));
    }
}
