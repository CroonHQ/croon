<?php

declare(strict_types=1);

namespace Croon\Webhooks;

use Croon\Content\RecordChange;
use Croon\Content\RecordChangeKind;
use Croon\Content\RecordObserver;
use Croon\Deploys\BuildStatus;
use Croon\Deploys\Deploy;
use Croon\Deploys\DeployBuild;
use Croon\Schema\Schema;
use Croon\Schema\SchemaObserver;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use DateInterval;
use DateTimeZone;

/**
 * Queues webhook deliveries for changes, in the transaction of the change:
 * a change that rolls back never calls anyone, and one that commits is never
 * lost. Bursts are coalesced: while a webhook's delivery waits for its first
 * attempt (`debounceSeconds` after the first event), new events join it, so
 * publishing many records triggers one build. It remembers the deliveries
 * this request created, which the request then waits for and sends after
 * its response (`WebhookSender::afterResponse()`).
 */
final class WebhookQueue implements RecordObserver, SchemaObserver
{
    /**
     * Events one delivery lists at most; a longer burst (a conversion
     * rewriting every record, a mass publish) is counted in one last
     * `events.omitted` entry instead, so it still triggers one build.
     */
    public const int MAX_EVENTS = 100;

    /** @var list<string> */
    private array $created = [];

    public function __construct(
        private readonly WebhookRepository $webhooks,
        private readonly DeliveryRepository $deliveries,
        private readonly Clock $clock,
    ) {}

    public function recordChanged(RecordChange $change): void
    {
        $event = match ($change->kind) {
            RecordChangeKind::Created => WebhookEvent::RecordCreated,
            RecordChangeKind::Published => WebhookEvent::RecordPublished,
            RecordChangeKind::Unpublished => WebhookEvent::RecordUnpublished,
            RecordChangeKind::Deleted => $change->published ? WebhookEvent::RecordDeleted : null,
            RecordChangeKind::Rewritten => $change->published ? WebhookEvent::RecordRewritten : null,
            // One move is one event: the records renumbered around it are not moves.
            RecordChangeKind::Moved => $change->published && ! $change->renumbered ? WebhookEvent::RecordMoved : null,
            default => null,
        };

        if ($event === null) {
            return;
        }

        $record = $change->record;
        // Only what sites see now has languages: null for every language.
        $hasLocales = in_array($event, [WebhookEvent::RecordPublished, WebhookEvent::RecordRewritten, WebhookEvent::RecordMoved], true);
        $this->queue($event, $change->model->id, [
            'event' => $event->value,
            'record' => [
                'id' => $record->id,
                'model' => $change->model->apiKey,
                ...($hasLocales ? ['locales' => $record->publishedLocales] : []),
            ],
            'at' => $this->now(),
        ]);
    }

    public function schemaChanged(Schema $after): void
    {
        $this->queue(WebhookEvent::SchemaChanged, null, [
            'event' => WebhookEvent::SchemaChanged->value,
            'schema' => ['hash' => $after->hash()],
            'at' => $this->now(),
        ]);
    }

    /**
     * Queues the `deploy.*` event of what a site's build just reported to
     * `$deploy`, for the webhooks that chose it.
     */
    public function buildReported(Deploy $deploy, DeployBuild $build): void
    {
        $event = match ($build->status) {
            BuildStatus::Building => WebhookEvent::DeployStarted,
            BuildStatus::Succeeded => WebhookEvent::DeploySucceeded,
            BuildStatus::Failed => WebhookEvent::DeployFailed,
        };
        $this->queue($event, null, [
            'event' => $event->value,
            'deploy' => ['id' => $deploy->id, 'name' => $deploy->name],
            'build' => ['id' => $build->id, 'source' => $build->source->value, 'reason' => $build->reason],
            'at' => $this->now(),
        ]);
    }

    /**
     * Queues a test delivery, due at once.
     */
    public function test(Webhook $webhook): Delivery
    {
        return $this->create($webhook->id, [['event' => WebhookEvent::Test->value, 'at' => $this->now()]], 0, test: true);
    }

    /**
     * Queues the events of an earlier delivery again, due at once.
     */
    public function redeliver(Delivery $delivery): Delivery
    {
        return $this->create($delivery->webhookId, $delivery->events, 0, $delivery->test, $delivery->id);
    }

    /**
     * Queues a run of a deploy (a `deploy.run` event), due at once and sent
     * after the response. A run of it not attempted yet (a second click
     * before the first went out) is reused instead, made due at once.
     */
    public function run(Webhook $webhook): Delivery
    {
        $waiting = $this->deliveries->gathering($webhook->id);
        $now = Timestamp::format($this->clock->now());

        if ($waiting !== null && $this->deliveries->replaceEvents($waiting->id, $waiting->events, min($waiting->dueAt, $now))) {
            $this->created[] = $waiting->id;

            return $this->deliveries->find($waiting->id) ?? $waiting;
        }

        return $this->create($webhook->id, [['event' => WebhookEvent::DeployRun->value, 'at' => $this->now()]], 0);
    }

    /**
     * IDs of the deliveries this request created.
     *
     * @return list<string>
     */
    public function created(): array
    {
        return $this->created;
    }

    /**
     * @param  array<string, mixed>  $entry  the event as the payload lists it
     */
    private function queue(WebhookEvent $event, ?string $modelId, array $entry): void
    {
        foreach ($this->webhooks->all() as $webhook) {
            if (! $webhook->wants($event, $modelId)) {
                continue;
            }

            $gathering = $this->deliveries->gathering($webhook->id);

            // A delivery claimed since it was read takes no more events.
            if ($gathering === null || ! $this->deliveries->replaceEvents($gathering->id, self::joined($gathering->events, $entry))) {
                $this->create($webhook->id, [$entry], $webhook->debounceSeconds);
            }
        }
    }

    /**
     * `$events` with `$entry` added, or counted once the list is full.
     *
     * @param  list<array<mixed>>  $events
     * @param  array<string, mixed>  $entry
     * @return list<array<mixed>>
     */
    private static function joined(array $events, array $entry): array
    {
        if (count($events) < self::MAX_EVENTS) {
            return [...$events, $entry];
        }

        $last = array_pop($events);

        if (($last['event'] ?? null) === Delivery::OMITTED) {
            $count = $last['count'] ?? 0;

            return [...$events, ['event' => Delivery::OMITTED, 'count' => (is_int($count) ? $count : 0) + 1]];
        }

        return [...$events, $last, ['event' => Delivery::OMITTED, 'count' => 1]];
    }

    /**
     * @param  list<array<mixed>>  $events
     */
    private function create(string $webhookId, array $events, int $delaySeconds, bool $test = false, ?string $redeliveryOf = null): Delivery
    {
        $now = $this->clock->now();
        $delivery = new Delivery(
            id: Uuid::v7(),
            webhookId: $webhookId,
            events: $events,
            test: $test,
            redeliveryOf: $redeliveryOf,
            status: DeliveryStatus::Pending,
            attempts: 0,
            dueAt: Timestamp::format($now->add(new DateInterval("PT{$delaySeconds}S"))),
            leaseUntil: null,
            statusCode: null,
            durationMs: null,
            responseExcerpt: null,
            error: null,
            createdAt: Timestamp::format($now),
            lastAttemptAt: null,
        );
        $this->deliveries->create($delivery);
        $this->created[] = $delivery->id;

        return $delivery;
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
