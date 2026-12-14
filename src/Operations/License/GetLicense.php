<?php

declare(strict_types=1);

namespace Croon\Operations\License;

use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * The Pro key the installation keeps, without asking the license service:
 * its last four characters, whether it is activated, the domains it
 * covers, when the service last answered, and why it last failed; or null
 * without a key.
 */
final readonly class GetLicense extends LicenseOperation
{
    public function name(): string
    {
        return 'license.get';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Shows the Pro key this installation keeps (only its last four characters), whether it is activated, the domains it covers, and when the license service last answered; `license` is null without a key.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return self::answer($this->license->current());
    }
}
