<?php

declare(strict_types=1);

namespace Croon\Operations\License;

use Croon\License\ProLicense;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Update\ProChecker;

/**
 * Forgets the Pro key and its token, so Pro counts as not activated here
 * from the next request on (local hosts excepted). The license keeps its
 * domains at the service; entering the key again brings the token back.
 * The last check for Pro, made with the key, is forgotten too.
 */
final readonly class RemoveLicense extends LicenseOperation
{
    public function __construct(
        ProLicense $license,
        private ProChecker $pro,
    ) {
        parent::__construct($license);
    }

    public function name(): string
    {
        return 'license.remove';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Forgets the Croon Pro key and its activation on this installation; entering the key again restores them. Returns what `license.get` does.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $this->license->remove();
        $this->pro->forget();

        return self::answer(null);
    }
}
