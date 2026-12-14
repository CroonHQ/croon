<?php

declare(strict_types=1);

namespace Croon\Content\History;

use Croon\Content\ChangeOrigin;
use Croon\Content\Record;
use Croon\Content\RecordChange;
use Croon\Content\RecordChangeKind;
use Croon\Content\RecordObserver;
use Croon\Content\RecordStatus;
use Croon\Database\Connection;
use Croon\Project\ProjectSettingsRepository;
use Croon\Schema\CanonicalJson;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;

/**
 * Records' revisions (`record_revisions`), written as a record observer in
 * the transaction of each write, so the panel, agents, package imports,
 * seeders, and the scheduler all leave the same history: one revision per
 * creation, draft save, publication, and unpublication, and one for a
 * package rewriting a record that was here. A save that leaves the draft
 * as the last revision has it adds none. Moves and field conversions are
 * not revisions: neither is an editor's change to the values. Each record
 * keeps its newest revisions, as many as the project's `keepRevisions`,
 * pruned on its next revision, and also, while it is published, the
 * newest revision whose draft was the published version, so what sites
 * see can always be brought back. Deleting a record deletes its history.
 */
final class RevisionRepository implements RecordObserver
{
    /** Revisions deleted in one statement when a record's history is pruned. */
    private const int DELETE_BATCH = 100;

    /** How many revisions a record keeps, read on this repository's first revision. */
    private ?int $keep = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly ProjectSettingsRepository $settings,
        private readonly Clock $clock,
    ) {}

    public function recordChanged(RecordChange $change): void
    {
        if ($change->kind === RecordChangeKind::Deleted) {
            $this->connection->execute(
                'DELETE FROM ' . $this->connection->table('record_revisions') . ' WHERE record_id = :id',
                ['id' => $change->record->id],
            );

            return;
        }

        $imported = $change->origin === ChangeOrigin::Import;
        $action = match ($change->kind) {
            RecordChangeKind::Created => RevisionAction::Created,
            RecordChangeKind::Updated => RevisionAction::Saved,
            RecordChangeKind::Published => RevisionAction::Published,
            RecordChangeKind::Unpublished => $imported ? RevisionAction::Imported : RevisionAction::Unpublished,
            RecordChangeKind::Rewritten => $imported ? RevisionAction::Imported : null,
            default => null,
        };

        if ($action === null || ($action === RevisionAction::Saved && $this->repeatsLatest($change->record))) {
            return;
        }

        $record = $change->record;
        $this->connection->execute(
            'INSERT INTO ' . $this->connection->table('record_revisions')
            . ' (id, record_id, model_id, action, origin, status, draft, draft_locales, actor_id, created_at)'
            . ' VALUES (:id, :record, :model, :action, :origin, :status, :draft, :locales, :actor, :now)',
            [
                'id' => Uuid::v7(),
                'record' => $record->id,
                'model' => $record->modelId,
                'action' => $action->value,
                'origin' => $change->origin->value,
                'status' => self::status($record)->value,
                'draft' => CanonicalJson::encode((object) $record->draft),
                'locales' => Record::encodeLocales($record->draftLocales),
                'actor' => $record->updatedBy,
                'now' => Timestamp::format($this->clock->now()),
            ],
        );
        $this->prune($record, $this->keep ??= $this->settings->get()->keepRevisions);
    }

    public function find(string $id): ?Revision
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('record_revisions') . ' WHERE id = :id',
            ['id' => $id],
        )[0] ?? null;

        return $row === null ? null : Revision::fromRow($row);
    }

    /**
     * A record's revisions, newest first, `$limit` at a time, after the
     * revision `$before` when given (IDs are time-ordered, so they work as
     * a cursor).
     *
     * @return list<Revision>
     */
    public function forRecord(string $recordId, int $limit, ?string $before = null): array
    {
        return array_map(Revision::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('record_revisions')
            . ' WHERE record_id = :record' . ($before === null ? '' : ' AND id < :before')
            . ' ORDER BY id DESC LIMIT ' . max(1, $limit),
            ['record' => $recordId] + ($before === null ? [] : ['before' => $before]),
        ));
    }

    /**
     * Deletes a record's revisions beyond its newest `$keep`, keeping the
     * newest one whose draft was the published version while the record
     * is published.
     */
    public function prune(Record $record, int $keep): void
    {
        $table = $this->connection->table('record_revisions');
        $rows = $this->connection->fetchAll(
            "SELECT id, status FROM {$table} WHERE record_id = :record ORDER BY id DESC",
            ['record' => $record->id],
        );
        $protected = null;

        foreach ($record->published === null ? [] : $rows as $row) {
            if ($row['status'] === RecordStatus::Published->value) {
                $protected = $row['id'];

                break;
            }
        }

        $ids = array_values(array_filter(
            array_column(array_slice($rows, max(1, $keep)), 'id'),
            static fn(mixed $id): bool => is_string($id) && $id !== $protected,
        ));

        foreach (array_chunk($ids, self::DELETE_BATCH) as $chunk) {
            $parameters = [];

            foreach ($chunk as $index => $id) {
                $parameters["id{$index}"] = $id;
            }

            $this->connection->execute(
                "DELETE FROM {$table} WHERE id IN (:" . implode(', :', array_keys($parameters)) . ')',
                $parameters,
            );
        }
    }

    /**
     * Whether a record's newest revision already holds its draft and
     * languages as they are now.
     */
    private function repeatsLatest(Record $record): bool
    {
        $latest = $this->forRecord($record->id, 1)[0] ?? null;

        return $latest !== null
            && $latest->draftLocales === $record->draftLocales
            && Record::sameValues($latest->draft, $record->draft);
    }

    /**
     * The record's status as stored: languages are compared as stored, the
     * project's are not at hand here.
     */
    private static function status(Record $record): RecordStatus
    {
        return match (true) {
            $record->published === null => RecordStatus::Draft,
            Record::sameValues($record->published, $record->draft) && $record->publishedLocales === $record->draftLocales => RecordStatus::Published,
            default => RecordStatus::Changed,
        };
    }
}
