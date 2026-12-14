<?php

declare(strict_types=1);

namespace Croon\Deploys;

use Croon\Database\Connection;
use Croon\Webhooks\DeliveryRepository;
use Croon\Webhooks\WebhookKind;
use Croon\Webhooks\WebhookRepository;

/**
 * Deploys, kept as webhooks of kind `deploy` (`WebhookRepository`, which
 * encrypts their URL), with what the top bar shows of each: its latest run
 * (the call of its hook, or the build its site reported, whichever is
 * newer) and how many changes sites see went out since it last deployed.
 */
final readonly class DeployRepository
{
    public function __construct(
        private WebhookRepository $webhooks,
        private DeliveryRepository $deliveries,
        private DeployBuildRepository $builds,
        private Connection $connection,
    ) {}

    /**
     * Every deploy, by name.
     *
     * @return list<Deploy>
     */
    public function all(): array
    {
        return array_map(Deploy::fromWebhook(...), $this->webhooks->all(WebhookKind::Deploy));
    }

    public function find(string $id): ?Deploy
    {
        $webhook = $this->webhooks->find($id);

        return $webhook !== null && $webhook->kind === WebhookKind::Deploy ? Deploy::fromWebhook($webhook) : null;
    }

    public function save(Deploy $deploy, string $actorId): void
    {
        $this->webhooks->save($deploy->toWebhook(), $actorId);
    }

    /**
     * Deletes a deploy with its runs, those still waiting too, and its builds.
     */
    public function delete(string $id): void
    {
        $this->webhooks->delete($id);
        $this->builds->deleteFor($id);
    }

    /**
     * The newer of the deploy's latest call of its hook and the latest
     * build its site reported. A call shows only when it came after that
     * build started and the build did not follow it, so a build reported
     * never hides behind the call that started it, and a new call is never
     * hidden by an older build.
     */
    public function lastRun(Deploy $deploy): ?DeployRun
    {
        $delivery = $this->deliveries->latest($deploy->id, 1)[0] ?? null;
        $build = $this->builds->latest($deploy->id);

        if ($build === null) {
            return $delivery === null ? null : DeployRun::fromDelivery($delivery);
        }

        $calledLater = $delivery !== null && $delivery->id !== $build->runId
            && ($delivery->lastAttemptAt ?? $delivery->createdAt) > ($build->startedAt ?? $build->at());

        return $calledLater ? DeployRun::fromDelivery($delivery) : DeployRun::fromBuild($build);
    }

    /**
     * When its site last reported a build, or null if it never did (or no
     * longer has one kept).
     */
    public function lastReportAt(Deploy $deploy): ?string
    {
        return $this->builds->latest($deploy->id)?->updatedAt;
    }

    /**
     * How many changes sites see (the change log's published changes: the
     * events that make webhooks fire) were made after the deploy's site
     * last deployed. Once its site reports builds, only a succeeded build
     * deploys: after the latest one started, or since the deploy was added
     * while none succeeded, however the hook answered. Before any report,
     * after its last received run started calling its hook (the change
     * log's position then), or since it was added: one query. Changes
     * older than the change log keeps are no longer counted.
     */
    public function pendingChanges(Deploy $deploy): int
    {
        // Comparing with NULL (nothing deployed noted yet) falls back to time.
        $count = $this->connection->fetchValue(
            'SELECT COUNT(*) FROM ' . $this->connection->table('content_changes')
            . ' WHERE published = 1 AND COALESCE(position > CASE WHEN EXISTS (SELECT 1 FROM ' . $this->connection->table('deploy_builds') . ' WHERE deploy_id = :reported)'
            . ' THEN (SELECT MAX(start_position) FROM ' . $this->connection->table('deploy_builds') . " WHERE deploy_id = :build_deploy AND status = 'succeeded')"
            . ' ELSE (SELECT MAX(start_position) FROM ' . $this->connection->table('webhook_deliveries') . " WHERE webhook_id = :id AND status = 'succeeded')"
            . ' END, changed_at > :created) = 1',
            ['reported' => $deploy->id, 'build_deploy' => $deploy->id, 'id' => $deploy->id, 'created' => $deploy->createdAt],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * A deploy as the top bar shows it: its name, how many changes wait
     * for it, its latest run, and whether its site ever reported a build
     * (then a received call is followed by one); never its URL.
     *
     * @return array<string, mixed>
     */
    public function status(Deploy $deploy): array
    {
        return [
            'id' => $deploy->id,
            'name' => $deploy->name,
            'pendingChanges' => $this->pendingChanges($deploy),
            'lastRun' => $this->lastRun($deploy)?->toArray(),
            'reported' => $this->lastReportAt($deploy) !== null,
        ];
    }
}
