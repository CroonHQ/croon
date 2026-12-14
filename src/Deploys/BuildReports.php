<?php

declare(strict_types=1);

namespace Croon\Deploys;

use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use Croon\Webhooks\WebhookQueue;
use DateInterval;

/**
 * Records what a site's build reports to its deploy. `started` begins a
 * build; `succeeded` and `failed` end the one under way, or record a build
 * that reported only its end. A new build is Croon's when it follows a
 * run of the deploy whose hook answered in the last `MATCH_MINUTES` and
 * that no build followed yet, and came from elsewhere otherwise. Either
 * way it starts from where the change log stands at its first report:
 * a build reports `started` before it reads content, so it carries every
 * change made until then, those after the run that started it too. Each
 * report queues the matching `deploy.*` event for webhooks, in the same
 * transaction.
 */
final readonly class BuildReports
{
    /** How long after its hook answered a run can still be the one a build follows. */
    public const int MATCH_MINUTES = 15;

    /** The longest reason kept, in characters; a longer one is cut. */
    public const int REASON_LENGTH = 200;

    public function __construct(
        private DeployBuildRepository $builds,
        private Connection $connection,
        private Clock $clock,
        private ?WebhookQueue $queue,
    ) {}

    public function record(Deploy $deploy, BuildReport $report, ?string $reason): DeployBuild
    {
        return $this->connection->transaction(function () use ($deploy, $report, $reason): DeployBuild {
            $now = Timestamp::format($this->clock->now());
            $reason = $reason === null || trim($reason) === '' ? null : mb_substr(trim($reason), 0, self::REASON_LENGTH);
            $latest = $this->builds->latest($deploy->id);

            $finishes = $report !== BuildReport::Started && $latest?->status === BuildStatus::Building;

            if ($finishes) {
                $build = new DeployBuild(
                    id: $latest->id,
                    deployId: $deploy->id,
                    status: $report->status(),
                    source: $latest->source,
                    runId: $latest->runId,
                    reason: $reason ?? $latest->reason,
                    startPosition: $latest->startPosition,
                    startedAt: $latest->startedAt,
                    finishedAt: $now,
                    updatedAt: $now,
                );
            } else {
                $since = Timestamp::format($this->clock->now()->sub(new DateInterval('PT' . self::MATCH_MINUTES . 'M')));
                $run = $this->builds->unclaimedRun($deploy->id, $since);
                $build = new DeployBuild(
                    id: Uuid::v7(),
                    deployId: $deploy->id,
                    status: $report->status(),
                    source: $run === null ? BuildSource::External : BuildSource::Croon,
                    runId: $run['id'] ?? null,
                    reason: $reason,
                    startPosition: $this->builds->position(),
                    startedAt: $report === BuildReport::Started ? $now : null,
                    finishedAt: $report === BuildReport::Started ? null : $now,
                    updatedAt: $now,
                );
            }

            if ($finishes) {
                $this->builds->finish($build);
            } else {
                $this->builds->insert($build);
            }

            $this->queue?->buildReported($deploy, $build);

            return $build;
        });
    }
}
