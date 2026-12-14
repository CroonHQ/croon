<?php

declare(strict_types=1);

namespace Croon\Content\Scheduling;

use Croon\Auth\ActorType;
use Croon\Content\ChangeOrigin;
use Croon\Content\RecordChange;
use Croon\Content\RecordChangeKind;
use Croon\Content\RecordObserver;
use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use DateTimeImmutable;

/**
 * Records' schedules (`record_schedules`): at most one publication and one
 * unpublication per record. As a record observer it ends a schedule in the
 * transaction of the write that carries it out, so a publication is never
 * made twice: the scheduler's write ends the schedule its runner holds, and
 * only that one, so a time planned again meanwhile stays; a publication by
 * hand ends the planned publication, and an unpublication by hand the
 * planned unpublication, both done already. Deleting a record deletes its
 * schedules. Runners claim a due schedule before acting on it (a
 * conditional write that only one of them wins), so two requests never act
 * on the same one.
 */
final readonly class ScheduleRepository implements RecordObserver
{
    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {}

    public function recordChanged(RecordChange $change): void
    {
        $action = match ($change->kind) {
            RecordChangeKind::Published => ScheduleAction::Publish,
            RecordChangeKind::Unpublished => ScheduleAction::Unpublish,
            default => null,
        };

        if ($change->kind === RecordChangeKind::Deleted) {
            $this->cancel($change->record->id);
        } elseif ($action !== null && $change->origin === ChangeOrigin::Schedule) {
            $this->connection->execute(
                'DELETE FROM ' . $this->connection->table('record_schedules')
                . ' WHERE record_id = :record AND action = :action AND claimed_until IS NOT NULL',
                ['record' => $change->record->id, 'action' => $action->value],
            );
        } elseif ($action !== null && $change->origin === ChangeOrigin::Edit) {
            $this->cancel($change->record->id, $action);
        }
    }

    /**
     * Plans `$action` for a record at `$at`, by the actor named, replacing
     * the one it had, failed or not.
     */
    public function set(string $recordId, string $modelId, ScheduleAction $action, DateTimeImmutable $at, ActorType $actorType, string $actorId): Schedule
    {
        $this->cancel($recordId, $action);
        $schedule = new Schedule(Uuid::v7(), $recordId, $modelId, $action, Timestamp::format($at), $actorType, $actorId, Timestamp::format($this->clock->now()));
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('record_schedules')
            . ' (id, record_id, model_id, action, due_at, actor_type, actor_id, created_at)'
            . ' VALUES (:id, :record, :model, :action, :due, :actor_type, :actor, :now)',
            [
                'id' => $schedule->id,
                'record' => $recordId,
                'model' => $modelId,
                'action' => $action->value,
                'due' => $schedule->dueAt,
                'actor_type' => $actorType->value,
                'actor' => $actorId,
                'now' => $schedule->createdAt,
            ],
        );

        return $schedule;
    }

    /**
     * Cancels a record's schedule for `$action`, or all of them with null;
     * answers how many it cancelled.
     */
    public function cancel(string $recordId, ?ScheduleAction $action = null): int
    {
        return $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('record_schedules')
            . ' WHERE record_id = :record' . ($action === null ? '' : ' AND action = :action'),
            ['record' => $recordId] + ($action === null ? [] : ['action' => $action->value]),
        );
    }

    /**
     * A record's schedules, by action.
     *
     * @return array<value-of<ScheduleAction>, Schedule>
     */
    public function forRecord(string $recordId): array
    {
        return $this->forRecords([$recordId])[$recordId] ?? [];
    }

    /**
     * The schedules of these records, by record ID, then by action; records
     * without any are left out.
     *
     * @param  list<string>  $recordIds
     * @return array<string, array<value-of<ScheduleAction>, Schedule>>
     */
    public function forRecords(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }

        $parameters = [];

        foreach (array_values(array_unique($recordIds)) as $index => $id) {
            $parameters["id{$index}"] = $id;
        }

        $schedules = [];

        foreach ($this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('record_schedules')
            . ' WHERE record_id IN (:' . implode(', :', array_keys($parameters)) . ')',
            $parameters,
        ) as $row) {
            $schedule = Schedule::fromRow($row);
            $schedules[$schedule->recordId][$schedule->action->value] = $schedule;
        }

        return $schedules;
    }

    public function find(string $id): ?Schedule
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('record_schedules') . ' WHERE id = :id',
            ['id' => $id],
        )[0] ?? null;

        return $row === null ? null : Schedule::fromRow($row);
    }

    /**
     * Up to `$limit` schedules due at `$now` that have not failed and no
     * runner holds, the earliest first.
     *
     * @return list<Schedule>
     */
    public function due(DateTimeImmutable $now, int $limit): array
    {
        return array_map(Schedule::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('record_schedules')
            . ' WHERE due_at <= :now AND failed_at IS NULL AND (claimed_until IS NULL OR claimed_until < :now)'
            . ' ORDER BY due_at, id LIMIT ' . max(1, $limit),
            ['now' => Timestamp::format($now)],
        ));
    }

    /**
     * Whether any schedule is due at `$now` that has not failed and no
     * runner holds: one indexed lookup, so a request learns there is
     * nothing to do before the scheduler is built.
     */
    public function hasDue(DateTimeImmutable $now): bool
    {
        return $this->due($now, 1) !== [];
    }

    /**
     * How many schedules are past their time and not done, failed ones
     * left out.
     */
    public function countDue(DateTimeImmutable $now): int
    {
        $count = $this->connection->fetchValue(
            'SELECT COUNT(*) FROM ' . $this->connection->table('record_schedules') . ' WHERE due_at <= :now AND failed_at IS NULL',
            ['now' => Timestamp::format($now)],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Holds a due schedule for one runner until `$until`; false when another
     * runner holds it, or it ended or failed since it was read.
     */
    public function claim(string $id, DateTimeImmutable $now, DateTimeImmutable $until): bool
    {
        return $this->connection->execute(
            'UPDATE ' . $this->connection->table('record_schedules')
            . ' SET claimed_until = :until WHERE id = :id AND due_at <= :now AND failed_at IS NULL'
            . ' AND (claimed_until IS NULL OR claimed_until < :now)',
            ['id' => $id, 'now' => Timestamp::format($now), 'until' => Timestamp::format($until)],
        ) === 1;
    }

    /**
     * Lets another run take a claimed schedule, such as one whose model was
     * being converted.
     */
    public function release(string $id): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->connection->table('record_schedules') . ' SET claimed_until = NULL WHERE id = :id',
            ['id' => $id],
        );
    }

    /**
     * Lets a later run try a claimed schedule again after an unexpected
     * error, counting the attempt.
     */
    public function retryLater(string $id): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->connection->table('record_schedules')
            . ' SET claimed_until = NULL, attempts = attempts + 1 WHERE id = :id',
            ['id' => $id],
        );
    }

    /**
     * Marks a schedule as failed, with why, so it is not tried again and
     * the record shows it until someone changes or cancels it.
     *
     * @param  array<string, string>  $errors  for `invalid`, what publishing still needs
     */
    public function fail(string $id, string $reason, array $errors = []): void
    {
        $this->connection->execute(
            'UPDATE ' . $this->connection->table('record_schedules')
            . ' SET claimed_until = NULL, failed_at = :now, errors = :errors WHERE id = :id',
            [
                'id' => $id,
                'now' => Timestamp::format($this->clock->now()),
                'errors' => json_encode(['reason' => $reason] + ($errors === [] ? [] : ['errors' => $errors]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ],
        );
    }

    /**
     * The schedules of records of these models, failed ones first, then
     * the soonest, `$limit` at a time from `$offset`, and how many there are.
     *
     * @param  list<string>  $modelIds
     * @return array{schedules: list<Schedule>, total: int}
     */
    public function page(array $modelIds, int $limit, int $offset): array
    {
        if ($modelIds === []) {
            return ['schedules' => [], 'total' => 0];
        }

        $parameters = [];

        foreach ($modelIds as $index => $id) {
            $parameters["model{$index}"] = $id;
        }

        $table = $this->connection->table('record_schedules');
        $where = 'model_id IN (:' . implode(', :', array_keys($parameters)) . ')';
        $rows = $this->connection->fetchAll(
            "SELECT * FROM {$table} WHERE {$where}"
            . ' ORDER BY CASE WHEN failed_at IS NULL THEN 1 ELSE 0 END, due_at, id'
            . ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $parameters,
        );
        $total = $this->connection->fetchValue("SELECT COUNT(*) FROM {$table} WHERE {$where}", $parameters);

        return ['schedules' => array_map(Schedule::fromRow(...), $rows), 'total' => is_numeric($total) ? (int) $total : 0];
    }
}
