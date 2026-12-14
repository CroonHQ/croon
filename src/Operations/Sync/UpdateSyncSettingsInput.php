<?php

declare(strict_types=1);

namespace Croon\Operations\Sync;

/**
 * The retention `sync.settings.update` sets.
 */
final readonly class UpdateSyncSettingsInput
{
    public function __construct(public int $retentionDays) {}
}
