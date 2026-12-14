<?php

declare(strict_types=1);

namespace Croon\Deploys;

/**
 * What a site's build reports to its deploy's report address
 * (`/api/deploys/{id}/reports/{key}`): that it started, or how it ended.
 */
enum BuildReport: string
{
    case Started = 'started';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /**
     * Where a build stands once this report is recorded.
     */
    public function status(): BuildStatus
    {
        return match ($this) {
            self::Started => BuildStatus::Building,
            self::Succeeded => BuildStatus::Succeeded,
            self::Failed => BuildStatus::Failed,
        };
    }
}
