<?php

declare(strict_types=1);

namespace Croon\Operations\Account;

use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * The signed-in person's preferences, with the defaults of those never
 * chosen.
 */
final readonly class GetPreferences extends PreferencesOperation
{
    public function name(): string
    {
        return 'account.preferences.get';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Returns the signed-in person\'s preferences, with the defaults of those never chosen. API tokens are refused with `users_only`.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return ['preferences' => $this->preferences->get($context->personId())->toArray()];
    }
}
