<?php

declare(strict_types=1);

namespace Croon\Operations\Pro;

use Croon\License\ProLicense;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Update\ProChecker;

/**
 * Asks the license service now which Croon Pro release the kept key
 * offers for this Croon, and answers `check` as `pro.status` does. It
 * renews the key's activation first, so a cancelled key never stays
 * activated beside a check that says the service refuses it. A
 * failure is an answer too: `check.error` says why (`no_license`,
 * `unreachable`, `unavailable`, the service's refusal of the key, or
 * why the manifest does not verify).
 */
final readonly class CheckPro extends ProOperation
{
    public function __construct(
        private ProLicense $license,
        private ProChecker $checker,
        private GetProStatus $status,
    ) {}

    public function name(): string
    {
        return 'pro.check';
    }

    /**
     * It calls out to the license service and keeps the outcome on disk.
     */
    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Renews the activation of the Croon Pro key with the license service, asks it which release the key offers for this Croon, and answers `check` as `pro.status` does; a failure is reported in `check.error`.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $this->license->refresh($context->now);

        return ['check' => $this->status->present($this->checker->check($context->now))];
    }
}
