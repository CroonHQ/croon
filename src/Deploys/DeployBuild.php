<?php

declare(strict_types=1);

namespace Croon\Deploys;

/**
 * A build of a deploy's site, as the site reported it: where it stands,
 * who started it (`runId`, the run of the deploy it followed, for those
 * Croon started), the reason a build gave, and where the change log stood
 * when it started (`startPosition`): a succeeded build carried every
 * change up to there. `startedAt` is null for a build that reported only
 * its end.
 */
final readonly class DeployBuild
{
    public function __construct(
        public string $id,
        public string $deployId,
        public BuildStatus $status,
        public BuildSource $source,
        public ?string $runId,
        public ?string $reason,
        public ?int $startPosition,
        public ?string $startedAt,
        public ?string $finishedAt,
        public string $updatedAt,
    ) {}

    /**
     * When it last changed: when it ended, or when it started.
     */
    public function at(): string
    {
        return $this->finishedAt ?? $this->startedAt ?? $this->updatedAt;
    }
}
