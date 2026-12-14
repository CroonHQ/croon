<?php

declare(strict_types=1);

namespace Croon\Content\Scheduling;

use Croon\Auth\ActorType;
use Croon\Support\Timestamp;
use UnexpectedValueException;

/**
 * A publication or unpublication planned for a record at a time (`dueAt`,
 * stored in UTC), by a person or an API token (`actorType`, `actorId`),
 * for whom the scheduler acts when it is due. A runner working on it holds
 * it until `claimedUntil`; `attempts` counts the runs an unexpected error
 * stopped. One that failed keeps when and why (`failure`:
 * `reason`, and for `invalid` the errors publishing gave, by field) until
 * it is changed or cancelled.
 */
final readonly class Schedule
{
    /**
     * @param  array{reason: string, errors?: array<string, string>}|null  $failure
     */
    public function __construct(
        public string $id,
        public string $recordId,
        public string $modelId,
        public ScheduleAction $action,
        public string $dueAt,
        public ActorType $actorType,
        public string $actorId,
        public string $createdAt,
        public ?string $claimedUntil = null,
        public int $attempts = 0,
        public ?string $failedAt = null,
        public ?array $failure = null,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn(string $column): string => is_string($row[$column] ?? null)
            ? $row[$column]
            : throw new UnexpectedValueException(sprintf('Schedule row has no "%s".', $column));
        $decoded = is_string($row['errors'] ?? null) ? json_decode($row['errors'], true, 16, JSON_THROW_ON_ERROR) : null;
        $failure = null;

        if (is_array($decoded) && is_string($decoded['reason'] ?? null)) {
            $errors = is_array($decoded['errors'] ?? null)
                ? array_filter($decoded['errors'], static fn(mixed $code, mixed $key): bool => is_string($code) && is_string($key), ARRAY_FILTER_USE_BOTH)
                : [];
            /** @var array<string, string> $errors */
            $failure = ['reason' => $decoded['reason']] + ($errors === [] ? [] : ['errors' => $errors]);
        }

        return new self(
            id: $text('id'),
            recordId: $text('record_id'),
            modelId: $text('model_id'),
            action: ScheduleAction::tryFrom($text('action')) ?? throw new UnexpectedValueException('Unknown schedule action.'),
            dueAt: $text('due_at'),
            actorType: ActorType::tryFrom($text('actor_type')) ?? ActorType::User,
            actorId: $text('actor_id'),
            createdAt: $text('created_at'),
            claimedUntil: is_string($row['claimed_until'] ?? null) ? $row['claimed_until'] : null,
            attempts: is_numeric($row['attempts'] ?? null) ? (int) $row['attempts'] : 0,
            failedAt: is_string($row['failed_at'] ?? null) ? $row['failed_at'] : null,
            failure: $failure,
        );
    }

    /**
     * For editors: when (ISO 8601 UTC), who planned it (`by`, as editors
     * are named, see `ActorNames`), and, once it failed, when and why.
     *
     * @param  array{type: string, name: string|null}|null  $by
     * @return array{action: string, at: string, by: array{type: string, name: string|null}|null, failedAt: string|null, failure: array{reason: string, errors?: array<string, string>}|null}
     */
    public function toArray(?array $by): array
    {
        return [
            'action' => $this->action->value,
            'at' => self::iso($this->dueAt),
            'by' => $by,
            'failedAt' => $this->failedAt === null ? null : self::iso($this->failedAt),
            'failure' => $this->failure,
        ];
    }

    private static function iso(string $stored): string
    {
        return Timestamp::parse($stored)->format('Y-m-d\TH:i:s\Z');
    }
}
