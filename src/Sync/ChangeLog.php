<?php

declare(strict_types=1);

namespace Croon\Sync;

use Croon\Content\RecordChange;
use Croon\Content\RecordChangeKind;
use Croon\Content\RecordObserver;
use Croon\Database\Connection;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use DateInterval;
use PDOException;

/**
 * The change log behind the sync API: every write to a record (but a
 * sample kept, which changes nothing it serves) appends a row at the next
 * position, in the transaction of the write. Taking the next position updates one row of `sync_state` first, which MySQL keeps locked
 * until the write commits, so positions are handed out in commit order and
 * a reader never sees a later position before an earlier one (SQLite has
 * one writer at a time anyway). Rows older than the retention are pruned
 * every hundred writes; `pruned_through` remembers how far, so a cursor
 * from before it is known to have missed changes.
 */
final readonly class ChangeLog implements RecordObserver
{
    /** Pruning runs when a position is a multiple of this. */
    private const int PRUNE_EVERY = 100;

    public function __construct(
        private Connection $connection,
        private SyncSettings $settings,
        private Clock $clock,
    ) {}

    public function recordChanged(RecordChange $change): void
    {
        // Keeping a sample changes nothing the sync API serves.
        if ($change->kind === RecordChangeKind::Kept) {
            return;
        }

        $state = $this->connection->table('sync_state');
        $this->connection->execute("UPDATE {$state} SET value = value + 1 WHERE name = 'last_change'");
        $position = $this->lastPosition();

        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('content_changes')
            . ' (position, record_id, model_id, kind, published, changed_at)'
            . ' VALUES (:position, :record, :model, :kind, :published, :now)',
            [
                'position' => $position,
                'record' => $change->record->id,
                'model' => $change->model->id,
                'kind' => $change->kind->value,
                'published' => $change->published ? 1 : 0,
                'now' => Timestamp::format($this->clock->now()),
            ],
        );

        if ($position % self::PRUNE_EVERY === 0) {
            $this->prune();
        }
    }

    /**
     * The position of the latest change, 0 before any.
     */
    public function lastPosition(): int
    {
        return $this->state('last_change');
    }

    /**
     * The change log's identity: a random number made once and left out of
     * backups, so a restored database starts a new one and cursors from
     * before the restore are known not to fit it.
     */
    public function epoch(): int
    {
        $epoch = $this->state('epoch');

        if ($epoch !== 0) {
            return $epoch;
        }

        try {
            $this->connection->execute(
                'INSERT INTO ' . $this->connection->table('sync_state') . " (name, value) VALUES ('epoch', :value)",
                ['value' => random_int(1, PHP_INT_MAX)],
            );
        } catch (PDOException) {
            // Another request made it first.
        }

        return $this->state('epoch');
    }

    /**
     * The latest position pruned: changes up to it are no longer listed.
     */
    public function prunedThrough(): int
    {
        return $this->state('pruned_through');
    }

    /**
     * Changes after `$position`, oldest first; only those to the published
     * version unless `$drafts`.
     *
     * @return list<Change>
     */
    public function after(int $position, bool $drafts, int $limit): array
    {
        $rows = $this->connection->fetchAll(
            'SELECT position, record_id, model_id, kind FROM ' . $this->connection->table('content_changes')
            . ' WHERE position > :position' . ($drafts ? '' : ' AND published = 1')
            . ' ORDER BY position LIMIT ' . max(1, $limit),
            ['position' => $position],
        );

        return array_map(Change::fromRow(...), $rows);
    }

    /**
     * Deletes the changes older than the retention.
     */
    public function prune(): void
    {
        $cutoff = $this->clock->now()->sub(new DateInterval('P' . $this->settings->retentionDays() . 'D'));
        $through = $this->connection->fetchValue(
            'SELECT MAX(position) FROM ' . $this->connection->table('content_changes') . ' WHERE changed_at < :cutoff',
            ['cutoff' => Timestamp::format($cutoff)],
        );

        if (! is_numeric($through)) {
            return;
        }

        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('content_changes') . ' WHERE position <= :through',
            ['through' => (int) $through],
        );
        $this->connection->execute(
            'UPDATE ' . $this->connection->table('sync_state') . " SET value = :through WHERE name = 'pruned_through' AND value < :through",
            ['through' => (int) $through],
        );
    }

    private function state(string $name): int
    {
        $value = $this->connection->fetchValue(
            'SELECT value FROM ' . $this->connection->table('sync_state') . ' WHERE name = :name',
            ['name' => $name],
        );

        return is_numeric($value) ? (int) $value : 0;
    }
}
