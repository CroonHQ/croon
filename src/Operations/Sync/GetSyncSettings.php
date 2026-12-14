<?php

declare(strict_types=1);

namespace Croon\Operations\Sync;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Sync\SyncSettings;

/**
 * The sync API's settings: `retentionDays`, how long changes stay in the
 * log, which is how long a site's sync cursor keeps working.
 */
final readonly class GetSyncSettings implements Operation
{
    public function __construct(private SyncSettings $settings) {}

    public function name(): string
    {
        return 'sync.settings.get';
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
        return new Description(
            "Returns the sync API's settings: `retentionDays`, how long changes stay in the log, which is how long a site's sync cursor keeps working.",
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return ['retentionDays' => $this->settings->retentionDays()];
    }
}
