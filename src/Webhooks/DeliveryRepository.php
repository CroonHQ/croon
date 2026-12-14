<?php

declare(strict_types=1);

namespace Croon\Webhooks;

use Croon\Database\Connection;

/**
 * The delivery queue and its history. A delivery is claimed before it is
 * sent (`sending` with a lease), so two requests do not send it at once;
 * one whose lease ran out (its request died, perhaps after sending) is
 * claimed again, counting the lost attempt. Delivery is therefore at least
 * once: receivers deduplicate on `X-Croon-Delivery`.
 */
final readonly class DeliveryRepository
{
    /** Deliveries kept per webhook; older finished ones are deleted. */
    public const int KEEP = 50;

    public function __construct(private Connection $connection) {}

    public function find(string $id): ?Delivery
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('webhook_deliveries') . ' WHERE id = :id',
            ['id' => $id],
        )[0] ?? null;

        return $row === null ? null : Delivery::fromRow($row);
    }

    /**
     * The delivery of a webhook still waiting for its first attempt, which
     * new events join instead of making another; tests and redeliveries
     * never take new events.
     */
    public function gathering(string $webhookId): ?Delivery
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('webhook_deliveries')
            . " WHERE webhook_id = :webhook AND status = 'pending' AND attempts = 0 AND test = 0 AND redelivery_of IS NULL"
            . ' ORDER BY id DESC LIMIT 1',
            ['webhook' => $webhookId],
        )[0] ?? null;

        return $row === null ? null : Delivery::fromRow($row);
    }

    public function create(Delivery $delivery): void
    {
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('webhook_deliveries')
            . ' (id, webhook_id, events, test, redelivery_of, status, attempts, due_at, created_at)'
            . ' VALUES (:id, :webhook, :events, :test, :redelivery_of, :status, 0, :due_at, :created_at)',
            [
                'id' => $delivery->id,
                'webhook' => $delivery->webhookId,
                'events' => self::encode($delivery->events),
                'test' => $delivery->test ? 1 : 0,
                'redelivery_of' => $delivery->redeliveryOf,
                'status' => $delivery->status->value,
                'due_at' => $delivery->dueAt,
                'created_at' => $delivery->createdAt,
            ],
        );
        $this->prune($delivery->webhookId);
    }

    /**
     * Replaces the events of a delivery that has not been attempted yet,
     * and with `$dueAt` when it is due; false when it was claimed meanwhile
     * (on MySQL, by another request between reading it and this write), so
     * the caller queues another.
     *
     * @param  list<array<mixed>>  $events
     */
    public function replaceEvents(string $id, array $events, ?string $dueAt = null): bool
    {
        return $this->connection->execute(
            'UPDATE ' . $this->connection->table('webhook_deliveries')
            . ' SET events = :events' . ($dueAt === null ? '' : ', due_at = :due_at')
            . " WHERE id = :id AND status = 'pending' AND attempts = 0",
            ['id' => $id, 'events' => self::encode($events)] + ($dueAt === null ? [] : ['due_at' => $dueAt]),
        ) === 1;
    }

    /**
     * IDs of deliveries to attempt now, the longest waiting first: pending
     * ones that are due and those whose sending lease ran out.
     *
     * @return list<string>
     */
    public function due(string $now, int $limit): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT id FROM ' . $this->connection->table('webhook_deliveries')
            . " WHERE (status = 'pending' AND due_at <= :now) OR (status = 'sending' AND lease_until < :now)"
            . ' ORDER BY due_at, id LIMIT ' . max(1, $limit),
            ['now' => $now],
        );

        return array_values(array_filter(array_column($rows, 'id'), is_string(...)));
    }

    /**
     * When the first of these deliveries still pending is due, if any.
     *
     * @param  list<string>  $ids
     */
    public function firstDue(array $ids): ?string
    {
        if ($ids === []) {
            return null;
        }

        $parameters = [];

        foreach ($ids as $index => $id) {
            $parameters["id{$index}"] = $id;
        }

        $due = $this->connection->fetchValue(
            'SELECT MIN(due_at) FROM ' . $this->connection->table('webhook_deliveries')
            . " WHERE status = 'pending' AND id IN (:" . implode(', :', array_keys($parameters)) . ')',
            $parameters,
        );

        return is_string($due) ? $due : null;
    }

    /**
     * Claims a delivery to send it: true when this request got it. It
     * notes where the change log stands as the attempt starts
     * (`start_position`): changes after it may have missed the call.
     */
    public function claim(string $id, string $now, string $leaseUntil): bool
    {
        // A lease that ran out was an attempt whose request died: it counts.
        return $this->connection->execute(
            'UPDATE ' . $this->connection->table('webhook_deliveries')
            . " SET attempts = attempts + CASE WHEN status = 'sending' THEN 1 ELSE 0 END, status = 'sending', lease_until = :lease,"
            . ' start_position = (SELECT value FROM ' . $this->connection->table('sync_state') . " WHERE name = 'last_change')"
            . " WHERE id = :id AND ((status = 'pending' AND due_at <= :now) OR (status = 'sending' AND lease_until < :now))",
            ['id' => $id, 'now' => $now, 'lease' => $leaseUntil],
        ) === 1;
    }

    /**
     * Saves an attempt's outcome: the delivery's new status, attempts, and
     * when it is due again.
     */
    public function finishAttempt(Delivery $delivery): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->connection->table('webhook_deliveries')
            . ' SET status = :status, attempts = :attempts, due_at = :due_at, lease_until = NULL,'
            . ' status_code = :status_code, duration_ms = :duration_ms, response_excerpt = :excerpt,'
            . ' error = :error, last_attempt_at = :last_attempt_at WHERE id = :id',
            [
                'id' => $delivery->id,
                'status' => $delivery->status->value,
                'attempts' => $delivery->attempts,
                'due_at' => $delivery->dueAt,
                'status_code' => $delivery->statusCode,
                'duration_ms' => $delivery->durationMs,
                'excerpt' => $delivery->responseExcerpt,
                'error' => $delivery->error,
                'last_attempt_at' => $delivery->lastAttemptAt,
            ],
        );
    }

    /**
     * The latest deliveries, newest first, of one webhook or of all; with
     * `$kind`, only those of webhooks of that kind.
     *
     * @return list<Delivery>
     */
    public function latest(?string $webhookId, int $limit, ?WebhookKind $kind = null): array
    {
        $conditions = [];
        $parameters = [];

        if ($webhookId !== null) {
            $conditions[] = 'webhook_id = :webhook';
            $parameters['webhook'] = $webhookId;
        }

        if ($kind !== null) {
            $conditions[] = 'webhook_id IN (SELECT id FROM ' . $this->connection->table('webhooks') . ' WHERE kind = :kind)';
            $parameters['kind'] = $kind->value;
        }

        return array_map(Delivery::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('webhook_deliveries')
            . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions))
            . ' ORDER BY id DESC LIMIT ' . max(1, $limit),
            $parameters,
        ));
    }

    /**
     * Deletes a webhook's finished deliveries beyond the newest `KEEP`.
     */
    private function prune(string $webhookId): void
    {
        $table = $this->connection->table('webhook_deliveries');
        $boundary = $this->connection->fetchValue(
            "SELECT id FROM {$table} WHERE webhook_id = :webhook ORDER BY id DESC LIMIT 1 OFFSET " . self::KEEP,
            ['webhook' => $webhookId],
        );

        if (is_string($boundary)) {
            $this->connection->execute(
                "DELETE FROM {$table} WHERE webhook_id = :webhook AND id <= :boundary AND status IN ('succeeded', 'failed')",
                ['webhook' => $webhookId, 'boundary' => $boundary],
            );
        }
    }

    /**
     * @param  list<array<mixed>>  $events
     */
    private static function encode(array $events): string
    {
        return json_encode($events, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
