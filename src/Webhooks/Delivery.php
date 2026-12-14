<?php

declare(strict_types=1);

namespace Croon\Webhooks;

use JsonException;
use UnexpectedValueException;

/**
 * One call of a webhook, with every attempt's outcome: the events it
 * carries (several when a burst was coalesced), where it stands, and what
 * the last attempt got back.
 */
final readonly class Delivery
{
    /** The last entry of a full delivery, counting the events left out. */
    public const string OMITTED = 'events.omitted';

    /**
     * @param  list<array<mixed>>  $events  as sent in the payload
     */
    public function __construct(
        public string $id,
        public string $webhookId,
        public array $events,
        public bool $test,
        public ?string $redeliveryOf,
        public DeliveryStatus $status,
        public int $attempts,
        public string $dueAt,
        public ?string $leaseUntil,
        public ?int $statusCode,
        public ?int $durationMs,
        public ?string $responseExcerpt,
        public ?string $error,
        public string $createdAt,
        public ?string $lastAttemptAt,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null)
            ? $row[$column]
            : throw new UnexpectedValueException(sprintf('Delivery row has no "%s".', $column));
        $optionalText = static fn(string $column): ?string => is_string($row[$column] ?? null) ? $row[$column] : null;
        $optionalInt = static fn(string $column): ?int => is_numeric($row[$column] ?? null) ? (int) $row[$column] : null;

        try {
            $events = json_decode($text('events'), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $events = [];
        }

        return new self(
            id: $text('id'),
            webhookId: $text('webhook_id'),
            events: is_array($events) ? array_values(array_filter($events, is_array(...))) : [],
            test: (bool) filter_var($row['test'] ?? false, FILTER_VALIDATE_BOOL),
            redeliveryOf: $optionalText('redelivery_of'),
            status: DeliveryStatus::tryFrom($text('status')) ?? DeliveryStatus::Failed,
            attempts: $optionalInt('attempts') ?? 0,
            dueAt: $text('due_at'),
            leaseUntil: $optionalText('lease_until'),
            statusCode: $optionalInt('status_code'),
            durationMs: $optionalInt('duration_ms'),
            responseExcerpt: $optionalText('response_excerpt'),
            error: $optionalText('error'),
            createdAt: $text('created_at'),
            lastAttemptAt: $optionalText('last_attempt_at'),
        );
    }

    /**
     * The names of its events, each once, in order.
     *
     * @return list<string>
     */
    public function eventNames(): array
    {
        $names = array_filter(array_column($this->events, 'event'), static fn(mixed $name): bool => is_string($name) && $name !== self::OMITTED);

        return array_values(array_unique($names));
    }

    /**
     * How many events it carries, those counted as omitted too.
     */
    public function eventCount(): int
    {
        $count = 0;

        foreach ($this->events as $event) {
            $omitted = ($event['event'] ?? null) === self::OMITTED ? ($event['count'] ?? 0) : 1;
            $count += is_int($omitted) ? $omitted : 0;
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'webhookId' => $this->webhookId,
            'events' => $this->eventNames(),
            'eventCount' => $this->eventCount(),
            'test' => $this->test,
            'redeliveryOf' => $this->redeliveryOf,
            'status' => $this->status->value,
            'attempts' => $this->attempts,
            'nextAttemptAt' => $this->status === DeliveryStatus::Pending ? $this->dueAt : null,
            'statusCode' => $this->statusCode,
            'durationMs' => $this->durationMs,
            'responseExcerpt' => $this->responseExcerpt,
            'error' => $this->error,
            'createdAt' => $this->createdAt,
            'lastAttemptAt' => $this->lastAttemptAt,
        ];
    }
}
