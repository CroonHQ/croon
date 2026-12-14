<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

use Croon\License\ProLicense;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Pro\GetProStatus;
use Croon\Operations\Shape;
use Croon\Update\ProChecker;
use Croon\Update\UpdateChecker;

/**
 * Asks the release feed for its latest release now, and answers `check`
 * as `updates.status` does. A feed that cannot be reached, or a manifest
 * that does not verify, is an answer too: `check.error` says why
 * (`unreachable`, `feed_unavailable`, `feed_invalid`, `signature_invalid`,
 * `no_release_key`, ...). With a Pro key kept, it also renews the key's
 * activation token and checks for the Pro release the key offers, which
 * the panel's daily check makes daily; `proUpdate` is its version when it
 * can be installed, or null.
 */
final readonly class CheckForUpdates extends UpdateOperation
{
    public function __construct(
        private UpdateChecker $checker,
        private GetUpdateStatus $status,
        private ProLicense $license,
        private ProChecker $pro,
        private GetProStatus $proStatus,
    ) {}

    public function name(): string
    {
        return 'updates.check';
    }

    /**
     * It calls out to the feed and keeps the outcome on disk, so read-only
     * tokens may not run it, and it is logged.
     */
    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Asks the release feed for its latest release now and answers `check` as `updates.status` does; an unreachable feed or unverifiable manifest is reported in `check.error`. With a Croon Pro key kept, also renews its activation with the license service and answers in `proUpdate` the version of the Pro release to install, or null.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $check = $this->checker->check($context->now);

        if ($this->license->refresh($context->now) !== null) {
            $this->pro->check($context->now);
        }

        return [
            'check' => $this->status->present($check),
            'proUpdate' => $this->proStatus->availableVersion($context->now),
        ];
    }
}
