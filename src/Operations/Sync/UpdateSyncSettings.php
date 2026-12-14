<?php

declare(strict_types=1);

namespace Croon\Operations\Sync;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Sync\SyncSettings;
use Croon\Validation\Input;

/**
 * Sets how many days the change log keeps changes (`retentionDays`, 1 to
 * 365). A shorter retention takes effect at the next pruning, and cursors
 * older than it then answer `410 cursor_expired`. Admins only.
 */
final readonly class UpdateSyncSettings implements Operation
{
    public function __construct(private SyncSettings $settings) {}

    public function name(): string
    {
        return 'sync.settings.update';
    }

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Sets how many days the change log keeps changes. Cursors older than the retention then answer `410 cursor_expired`.',
            Shape::object([
                'retentionDays' => Shape::integer('Days the change log keeps changes. 30 by default.', 1, 365)->optional(),
            ]),
        );
    }

    public function parse(array $input): UpdateSyncSettingsInput
    {
        $reader = new Input($input);
        $days = $reader->int('retentionDays', SyncSettings::DEFAULT_RETENTION_DAYS, 1, SyncSettings::MAX_RETENTION_DAYS);
        $reader->validate();

        return new UpdateSyncSettingsInput($days);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateSyncSettingsInput);
        $this->settings->saveRetentionDays($input->retentionDays, $context->actor->id);

        return ['retentionDays' => $input->retentionDays];
    }
}
