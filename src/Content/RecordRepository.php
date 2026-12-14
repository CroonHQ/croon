<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Config\DatabaseDriver;
use Croon\Content\Query\Condition;
use Croon\Content\Query\Filter;
use Croon\Content\Query\Sort;
use Croon\Database\Connection;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Schema\CanonicalJson;
use Croon\Schema\Conversions\RecordModels;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\ContainsBlocks;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\IndexValue;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use PDOException;

/**
 * Stores records and keeps the value index in step with them: every write
 * reindexes the record in the same transaction. Fields that hold blocks
 * are indexed by the records and assets they link to, at any depth, so
 * links and asset usage find them; the schema tells what their blocks hold.
 * Observers hear of every write in the same transaction (the sync API's
 * change log, webhooks). Each write also stores whether the record is
 * pending (`Record::pending()`), so lists of unpublished changes and their
 * counts read one indexed column. Every record has a position in its
 * model, a step after the last one when it is created, which a model with
 * a manual order lists its records by (`move()`). Sample records are
 * marked when created and found by that mark (`samples()`); outside
 * development, a sample someone changes (an edit, a restored revision)
 * becomes theirs and loses the mark, so removing samples never takes
 * what a person wrote. A repository tells observers what made its writes
 * (`withOrigin()`): an edit by default. The record of a singleton carries
 * its model in a uniquely indexed column (`singleton_model_id`), so the
 * database refuses a second one that a count before it could not see.
 */
final readonly class RecordRepository implements RecordModels
{
    /** Records read at a time when their pending state is stored again. */
    private const int BATCH = 200;

    /**
     * The gap between neighbouring positions when records are created or
     * numbered again: about ten moves into the same gap before the model's
     * records are numbered again.
     */
    public const int POSITION_STEP = 1024;

    /** SQLSTATE of a row refused by a unique index, on both drivers. */
    private const string DUPLICATE = '23000';

    private FieldValues $values;

    /**
     * @param  list<RecordObserver>  $observers
     * @param  bool  $keepsSamples  whether a sample record stays one when someone changes it: in development only, so anywhere else is the default
     */
    public function __construct(
        private Connection $connection,
        private FieldTypes $types,
        private Clock $clock,
        private array $observers = [],
        private ChangeOrigin $origin = ChangeOrigin::Edit,
        private bool $keepsSamples = false,
    ) {
        $this->values = new FieldValues($types);
    }

    /**
     * The same repository, telling observers its writes come from
     * `$origin`: a package import, a seeder, a restored revision, or the
     * scheduler.
     */
    public function withOrigin(ChangeOrigin $origin): self
    {
        return new self($this->connection, $this->types, $this->clock, $this->observers, $origin, $this->keepsSamples);
    }

    public function find(string $id): ?Record
    {
        $row = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('records') . ' WHERE id = :id',
            ['id' => $id],
        )[0] ?? null;

        return $row === null ? null : Record::fromRow($row);
    }

    /**
     * Records with these IDs, by ID.
     *
     * @param  list<string>  $ids
     * @return array<string, Record>
     */
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $parameters = [];

        foreach ($ids as $index => $id) {
            $parameters["id{$index}"] = $id;
        }

        $rows = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('records')
            . ' WHERE id IN (:' . implode(', :', array_keys($parameters)) . ')',
            $parameters,
        );
        $records = array_map(Record::fromRow(...), $rows);

        return array_column($records, null, 'id');
    }

    /**
     * Records of a model for editors, most recently changed first, or in
     * the order of `$sorts` (field values of drafts), most recently changed
     * first among equals; with `$search`, only those whose title matches it,
     * and with `$filters`, only those that match every one (field values of
     * drafts).
     *
     * @param  list<Sort>  $sorts
     * @param  list<Filter>  $filters
     * @return list<Record>
     */
    public function latest(string $modelId, int $limit, int $offset, ?TitleSearch $search = null, array $sorts = [], array $filters = []): array
    {
        [$where, $parameters] = $this->modelCondition($modelId, $search, $filters);
        $order = $this->editorOrder($sorts, $parameters);

        return array_map(Record::fromRow(...), $this->connection->fetchAll(
            'SELECT r.* FROM ' . $this->connection->table('records')
            . " r WHERE {$where} ORDER BY {$order} LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $parameters,
        ));
    }

    /**
     * The `ORDER BY` of `latest()`: `$sorts` first (field values of drafts),
     * then the most recently changed.
     *
     * @param  list<Sort>  $sorts
     * @param  array<string, scalar|null>  $parameters
     */
    private function editorOrder(array $sorts, array &$parameters): string
    {
        $terms = [];

        foreach ($sorts as $index => $sort) {
            if ($sort->fieldId !== null) {
                $parameters['version'] = Version::Draft->value;
            }

            $terms = [...$terms, ...$sort->orderBy($this->connection, 'r', "order{$index}", $parameters)];
        }

        return implode(', ', [...$terms, 'r.updated_at DESC', 'r.id DESC']);
    }

    /**
     * Records whose relation fields point at the record `$id`, in either
     * version, most recently changed first, and how many there are.
     *
     * @param  list<string>  $fieldIds  the relation fields that may point at it
     * @return array{records: list<Record>, total: int}
     */
    public function linking(string $id, array $fieldIds, int $limit): array
    {
        if ($fieldIds === []) {
            return ['records' => [], 'total' => 0];
        }

        $parameters = ['target' => $id];

        foreach ($fieldIds as $index => $fieldId) {
            $parameters["field{$index}"] = $fieldId;
        }

        $fields = ':' . implode(', :', array_slice(array_keys($parameters), 1));
        $where = 'id IN (SELECT record_id FROM ' . $this->connection->table('record_values')
            . " WHERE field_id IN ({$fields}) AND text_value = :target)";
        $records = $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('records')
            . " WHERE {$where} ORDER BY updated_at DESC, id DESC LIMIT " . max(1, $limit),
            $parameters,
        );
        $total = $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $this->connection->table('records') . " WHERE {$where}", $parameters);

        return ['records' => array_map(Record::fromRow(...), $records), 'total' => is_numeric($total) ? (int) $total : 0];
    }

    /**
     * Records of a model in ID order, after `$afterId` when given, for work
     * that goes through every record in batches.
     *
     * @return list<Record>
     */
    public function batch(string $modelId, ?string $afterId, int $limit): array
    {
        return array_map(Record::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('records')
            . ' WHERE model_id = :model AND id > :after ORDER BY id LIMIT ' . max(1, $limit),
            ['model' => $modelId, 'after' => $afterId ?? ''],
        ));
    }

    /**
     * IDs of the records of some models after `$afterId`, in ID order, by
     * their model's ID, for a listing of all the content in pages; only
     * published ones with `$published`.
     *
     * @param  list<string>  $modelIds
     * @return array<string, string>
     */
    public function idsAfter(array $modelIds, string $afterId, bool $published, int $limit): array
    {
        if ($modelIds === []) {
            return [];
        }

        $parameters = ['after' => $afterId];

        foreach ($modelIds as $index => $modelId) {
            $parameters["model{$index}"] = $modelId;
        }

        $rows = $this->connection->fetchAll(
            'SELECT id, model_id FROM ' . $this->connection->table('records')
            . ' WHERE id > :after AND model_id IN (:' . implode(', :', array_slice(array_keys($parameters), 1)) . ')'
            . ($published ? ' AND published IS NOT NULL' : '')
            . ' ORDER BY id LIMIT ' . max(1, $limit),
            $parameters,
        );
        $ids = [];

        foreach ($rows as $row) {
            if (is_string($row['id'] ?? null) && is_string($row['model_id'] ?? null)) {
                $ids[$row['id']] = $row['model_id'];
            }
        }

        return $ids;
    }

    public function modelsOf(array $recordIds): array
    {
        $models = [];

        foreach ($this->findMany(array_values(array_unique($recordIds))) as $id => $record) {
            $models[$id] = $record->modelId;
        }

        return $models;
    }

    /**
     * How many records a model has; with `$search`, whose title matches it,
     * and with `$filters`, that match every one, as `latest()` lists them.
     *
     * @param  list<Filter>  $filters
     */
    public function countForModel(string $modelId, ?TitleSearch $search = null, array $filters = []): int
    {
        [$where, $parameters] = $this->modelCondition($modelId, $search, $filters);
        $count = $this->connection->fetchValue('SELECT COUNT(*) FROM ' . $this->connection->table('records') . " r WHERE {$where}", $parameters);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * How many sample records each model has, how many of them sites see
     * (`published`), and how many someone other than who made them changed
     * since (`edited`: work that removing samples would take, whoever
     * published or retouched the record afterwards), by model ID; models
     * without any are left out.
     *
     * @return array<string, array{samples: int, published: int, edited: int}>
     */
    public function sampleCounts(): array
    {
        $counts = [];
        $rows = $this->connection->fetchAll(
            'SELECT model_id, COUNT(*) AS total, SUM(CASE WHEN published IS NULL THEN 0 ELSE 1 END) AS live, SUM(sample_edited) AS edited FROM '
            . $this->connection->table('records') . ' WHERE sample = 1 GROUP BY model_id',
        );

        foreach ($rows as $row) {
            if (is_string($row['model_id'] ?? null) && is_numeric($row['total'] ?? null)) {
                $counts[$row['model_id']] = [
                    'samples' => (int) $row['total'],
                    'published' => is_numeric($row['live'] ?? null) ? (int) $row['live'] : 0,
                    'edited' => is_numeric($row['edited'] ?? null) ? (int) $row['edited'] : 0,
                ];
            }
        }

        return $counts;
    }

    public function hasSamples(string $modelId): bool
    {
        return $this->connection->fetchValue(
            'SELECT 1 FROM ' . $this->connection->table('records') . ' WHERE sample = 1 AND model_id = :model LIMIT 1',
            ['model' => $modelId],
        ) !== null;
    }

    /**
     * How many records link to sample records of `$modelIds` and would
     * stay, with links to nothing, once those are deleted, in either
     * version: by model ID, when only that model's samples are (models
     * without any are left out), and in `all`, when those of every model
     * are, where a sample that links goes too.
     *
     * @param  list<string>  $modelIds
     * @param  list<string>  $fieldIds  the fields that may link to them
     * @return array{models: array<string, int>, all: int}
     */
    public function linkingToSamples(array $modelIds, array $fieldIds): array
    {
        if ($modelIds === [] || $fieldIds === []) {
            return ['models' => [], 'all' => 0];
        }

        $parameters = [];

        foreach ($modelIds as $index => $modelId) {
            $parameters["model{$index}"] = $modelId;
        }

        $models = ':' . implode(', :', array_keys($parameters));
        $fields = [];

        foreach ($fieldIds as $index => $fieldId) {
            $fields[] = ":field{$index}";
            $parameters["field{$index}"] = $fieldId;
        }

        $records = $this->connection->table('records');
        $from = ' FROM ' . $this->connection->table('record_values') . " v INNER JOIN {$records} target ON target.id = {$this->connection->asId('v.text_value')}"
            . " INNER JOIN {$records} source ON source.id = v.record_id"
            . ' WHERE v.field_id IN (' . implode(', ', $fields) . ") AND target.sample = 1 AND target.model_id IN ({$models})";
        $counts = [];
        $rows = $this->connection->fetchAll(
            "SELECT target.model_id AS model_id, COUNT(DISTINCT source.id) AS total{$from}"
            . ' AND (source.sample = 0 OR source.model_id <> target.model_id) GROUP BY target.model_id',
            $parameters,
        );

        foreach ($rows as $row) {
            if (is_string($row['model_id'] ?? null) && is_numeric($row['total'] ?? null)) {
                $counts[$row['model_id']] = (int) $row['total'];
            }
        }

        $all = $this->connection->fetchValue("SELECT COUNT(DISTINCT source.id){$from} AND source.sample = 0", $parameters);

        return ['models' => $counts, 'all' => is_numeric($all) ? (int) $all : 0];
    }

    /**
     * Sample records of some models, in ID order, for removing them a
     * batch at a time.
     *
     * @param  list<string>  $modelIds
     * @return list<Record>
     */
    public function samples(array $modelIds, int $limit): array
    {
        if ($modelIds === []) {
            return [];
        }

        $parameters = [];

        foreach ($modelIds as $index => $modelId) {
            $parameters["model{$index}"] = $modelId;
        }

        return array_map(Record::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('records')
            . ' WHERE sample = 1 AND model_id IN (:' . implode(', :', array_keys($parameters)) . ') ORDER BY id LIMIT ' . max(1, $limit),
            $parameters,
        ));
    }

    /**
     * The condition on the records of a model, aliased `r`, matching
     * `$search` and `$filters` if given; filters on field values read the
     * drafts.
     *
     * @param  list<Filter>  $filters
     * @return array{0: string, 1: array<string, scalar|null>}
     */
    private function modelCondition(string $modelId, ?TitleSearch $search, array $filters = []): array
    {
        $where = ['r.model_id = :model'];
        $parameters = ['model' => $modelId];

        if ($search !== null) {
            [$condition, $searchParameters] = $search->condition($this->connection, $this->connection->table('record_values'));
            $where[] = $condition;
            $parameters = [...$parameters, ...$searchParameters];
        }

        // Only filters on field values read the index, and so name the version.
        foreach ($filters as $index => $filter) {
            if ($filter instanceof Condition) {
                $parameters['version'] = Version::Draft->value;
            }

            $where[] = $filter->where($this->connection, 'r', "filter{$index}", $parameters);
        }

        return [implode(' AND ', $where), $parameters];
    }

    /**
     * Creates a draft record, a step after the last one of its model. A
     * record that travels from another installation (a production seeder)
     * keeps its ID there (`$id`) and its place (`$position`). `$sample`
     * marks it as sample content. A second record of a singleton, created
     * since its count was read, is refused (`singleton_exists`).
     *
     * @param  array<string, mixed>  $values  stored values
     * @param  list<string>|null  $locales  the record's languages, null to follow every one
     */
    public function create(Model $model, Schema $schema, array $values, ?array $locales, string $actorId, ?string $id = null, ?int $position = null, bool $sample = false): Record
    {
        $now = Timestamp::format($this->clock->now());
        $position ??= $this->lastPosition($model->id) + self::POSITION_STEP;
        $record = new Record($id ?? Uuid::v7(), $model->id, $values, null, $now, $now, null, $locales, createdBy: $actorId, updatedBy: $actorId, position: $position, sample: $sample);

        try {
            $this->connection->execute(
                'INSERT INTO ' . $this->connection->table('records')
                . ' (id, model_id, singleton_model_id, draft, draft_locales, published, pending, created_by, updated_by, created_at, updated_at, published_at, position, sample)'
                . ' VALUES (:id, :model_id, :singleton, :draft, :locales, NULL, 1, :actor, :actor, :now, :now, NULL, :position, :sample)',
                [
                    'id' => $record->id,
                    'model_id' => $model->id,
                    'singleton' => self::singletonOf($model),
                    'draft' => CanonicalJson::encode((object) $values),
                    'locales' => Record::encodeLocales($locales),
                    'actor' => $actorId,
                    'now' => $now,
                    'position' => $position,
                    'sample' => (int) $sample,
                ],
            );
        } catch (PDOException $exception) {
            throw self::singletonTaken($exception, $model);
        }
        $this->reindex($record, $model, $schema);
        $this->notify(RecordChangeKind::Created, $record, $model, false);

        return $record;
    }

    /**
     * Writes a record that comes whole from another installation (a
     * content package), keeping its UUID, both versions with their
     * languages, its position, dates, and who created and changed it
     * (`$actorId` where it names nobody), and whether it is a sample and
     * someone else changed it since it was made: it replaces the record
     * with the UUID here, or is added. Observers hear of it as a new
     * record, then a publication when it has a published version; or as a rewrite of
     * both versions, or an unpublication when the version sites saw is
     * gone, with the record as it was (`RecordChange::$before`). Returns whether it is new here.
     * Refused (`singleton_exists`) when another request created the
     * singleton's record after the package's replaced the one here.
     */
    public function import(Record $record, Model $model, Schema $schema, string $actorId): bool
    {
        $before = $this->find($record->id);
        $table = $this->connection->table('records');
        $parameters = [
            'id' => $record->id,
            'model_id' => $model->id,
            'singleton_model_id' => self::singletonOf($model),
            'draft' => CanonicalJson::encode((object) $record->draft),
            'draft_locales' => Record::encodeLocales($record->draftLocales),
            'published' => $record->published === null ? null : CanonicalJson::encode((object) $record->published),
            'published_locales' => $record->published === null ? null : Record::encodeLocales($record->publishedLocales),
            'pending' => (int) $record->pending($schema),
            'created_by' => $record->createdBy ?? $actorId,
            'updated_by' => $record->updatedBy ?? $actorId,
            'created_at' => $record->createdAt,
            'updated_at' => $record->updatedAt,
            'published_at' => $record->publishedAt,
            'first_published_at' => $record->firstPublishedAt,
            'published_updated_at' => $record->published === null ? null : $record->publishedUpdatedAt ?? $record->publishedAt ?? $record->updatedAt,
            'position' => $record->position,
            'sample' => (int) $record->sample,
            'sample_edited' => (int) ($record->sample && $record->sampleEdited),
            // The draft's version counts changes here, so an imported record is a new version of the one it replaces.
            'version' => $before === null ? 1 : $before->version + 1,
        ];
        $columns = array_keys($parameters);

        if ($before === null) {
            try {
                $this->connection->execute("INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')', $parameters);
            } catch (PDOException $exception) {
                throw self::singletonTaken($exception, $model);
            }
        } else {
            $this->connection->execute(
                "UPDATE {$table} SET " . implode(', ', array_map(static fn(string $column): string => "{$column} = :{$column}", array_diff($columns, ['id']))) . ' WHERE id = :id',
                $parameters,
            );
        }
        $this->reindex($record, $model, $schema);

        if ($before === null) {
            $this->notify(RecordChangeKind::Created, $record, $model, false);

            if ($record->published !== null) {
                $this->notify(RecordChangeKind::Published, $record, $model, true);
            }

            return true;
        }

        $gone = $before->published !== null && $record->published === null;
        $this->notify($gone ? RecordChangeKind::Unpublished : RecordChangeKind::Rewritten, $record, $model, $before->published !== null || $record->published !== null, before: $before);

        return false;
    }

    /**
     * Saves the draft's values and languages. A sample whose values or
     * languages someone changes outside development stops being one; in
     * development it stays one, marked as edited when that someone is not
     * who made it. A save that changes nothing leaves it as it was. A
     * record without a published version saved as it was stays as pending
     * as it was, so one taken off the site comes back to the pending list
     * only when its draft changes. A change raises the draft's `version`,
     * and is refused when the stored draft is no longer the version
     * `$record` was read at, or the record was published or unpublished
     * since, which only a request running at the same time can cause: its
     * index would hold a published version no longer there. A save that
     * changes nothing then leaves the record as the other request wrote it.
     *
     * @param  array<string, mixed>  $values  stored values
     * @param  list<string>|null  $locales  the record's languages, null to follow every one
     *
     * @throws OperationConflict `changed`
     */
    public function saveDraft(Record $record, Model $model, Schema $schema, array $values, ?array $locales, string $actorId): Record
    {
        $now = Timestamp::format($this->clock->now());
        $unchanged = Record::sameValues($record->draft, $values)
            && RecordLocales::resolve($record->draftLocales, $schema) === RecordLocales::resolve($locales, $schema);
        $sample = $record->sample && ($this->keepsSamples || $unchanged || ! in_array($this->origin, [ChangeOrigin::Edit, ChangeOrigin::Restore], true));
        $sampleEdited = $sample && ($record->sampleEdited || (! $unchanged && $actorId !== $record->createdBy));
        $saved = new Record($record->id, $record->modelId, $values, $record->published, $record->createdAt, $now, $record->publishedAt, $locales, $record->publishedLocales, $record->createdBy, $actorId, $record->firstPublishedAt, $record->position, $sample, $sampleEdited, $record->publishedUpdatedAt, $unchanged ? $record->version : $record->version + 1);
        $keepsPending = $record->published === null && $unchanged;

        $written = $this->connection->execute(
            'UPDATE ' . $this->connection->table('records')
            . ' SET draft = :draft, draft_locales = :locales, pending = ' . ($keepsPending ? 'pending' : ':pending') . ', sample = :sample, sample_edited = :sample_edited, updated_by = :actor, updated_at = :now, version = :saved_version'
            . ' WHERE id = :id AND version = :version AND ' . self::samePublication($record),
            [
                'draft' => CanonicalJson::encode((object) $values),
                'sample' => (int) $sample,
                'sample_edited' => (int) $sampleEdited,
                'locales' => Record::encodeLocales($locales),
                ...($keepsPending ? [] : ['pending' => (int) $saved->pending($schema)]),
                'actor' => $actorId,
                'now' => $now,
                'saved_version' => $saved->version,
                'version' => $record->version,
                'id' => $record->id,
                ...($record->publishedUpdatedAt === null ? [] : ['publication' => $record->publishedUpdatedAt]),
            ],
        );

        // No row written: another request changed the draft after this one
        // read it, or, for a save that changes nothing, MySQL found the row
        // already as it would be. A change is refused; a save of nothing
        // keeps what is stored, whoever wrote it.
        if ($written === 0) {
            if (! $unchanged) {
                throw new OperationConflict('changed');
            }

            return $this->find($record->id) ?? $saved;
        }

        $this->reindex($saved, $model, $schema);
        $this->notify(RecordChangeKind::Updated, $saved, $model, false);

        return $saved;
    }

    /**
     * Makes a sample ordinary content, which removing samples leaves: the
     * mark goes, and with it whether someone else edited it. Neither
     * version changes, nor who last changed the record or when.
     */
    public function keep(Record $record, Model $model): Record
    {
        $kept = new Record($record->id, $record->modelId, $record->draft, $record->published, $record->createdAt, $record->updatedAt, $record->publishedAt, $record->draftLocales, $record->publishedLocales, $record->createdBy, $record->updatedBy, $record->firstPublishedAt, $record->position, publishedUpdatedAt: $record->publishedUpdatedAt, version: $record->version);

        $this->connection->execute(
            'UPDATE ' . $this->connection->table('records') . ' SET sample = 0, sample_edited = 0 WHERE id = :id',
            ['id' => $record->id],
        );
        $this->notify(RecordChangeKind::Kept, $kept, $model, false);

        return $kept;
    }

    /**
     * Replaces the values of both versions, as converting a field does, and
     * reindexes them for `$model`. The record counts as changed now, its
     * published version included, so caches and syncs see it, but who last edited it, its languages, and,
     * without a published version, whether it is pending stay.
     *
     * @param  array<string, mixed>  $draft  stored values
     * @param  array<string, mixed>|null  $published  stored values, null when not published
     */
    public function rewrite(Record $record, Model $model, Schema $schema, array $draft, ?array $published): Record
    {
        $now = Timestamp::format($this->clock->now());
        $rewritten = new Record($record->id, $record->modelId, $draft, $published, $record->createdAt, $now, $record->publishedAt, $record->draftLocales, $record->publishedLocales, $record->createdBy, $record->updatedBy, $record->firstPublishedAt, $record->position, $record->sample, $record->sampleEdited, $published === null ? null : $now, $record->version + 1);

        $this->connection->execute(
            'UPDATE ' . $this->connection->table('records') . ' SET draft = :draft, published = :published, pending = ' . ($published === null ? 'pending' : ':pending') . ', updated_at = :now, published_updated_at = :published_updated, version = version + 1 WHERE id = :id',
            [
                'draft' => CanonicalJson::encode((object) $draft),
                'published' => $published === null ? null : CanonicalJson::encode((object) $published),
                ...($published === null ? [] : ['pending' => (int) $rewritten->pending($schema)]),
                'now' => $now,
                'published_updated' => $rewritten->publishedUpdatedAt,
                'id' => $record->id,
            ],
        );
        $this->reindex($rewritten, $model, $schema);
        $this->notify(RecordChangeKind::Rewritten, $rewritten, $model, $published !== null);

        return $rewritten;
    }

    /**
     * Makes the draft, with its languages, the published version. The first
     * publication is kept once stored, also after unpublishing. What is
     * published is the draft of `$record`, the one the caller checked: it
     * is refused when the stored draft is no longer that version, which
     * only a request running at the same time can cause.
     *
     * @throws OperationConflict `changed`
     */
    public function publish(Record $record, Model $model, Schema $schema, string $actorId): Record
    {
        $now = Timestamp::format($this->clock->now());
        $published = new Record($record->id, $record->modelId, $record->draft, $record->draft, $record->createdAt, $record->updatedAt, $now, $record->draftLocales, $record->draftLocales, $record->createdBy, $actorId, $record->firstPublishedAt ?? $now, $record->position, $record->sample, $record->sampleEdited, $now, $record->version);

        $written = $this->connection->execute(
            'UPDATE ' . $this->connection->table('records')
            . ' SET published = :published, published_locales = :locales, pending = 0, published_at = :now, published_updated_at = :now,'
            . ' first_published_at = COALESCE(first_published_at, :first), updated_by = :actor WHERE id = :id AND version = :version',
            [
                'published' => CanonicalJson::encode((object) $record->draft),
                'locales' => Record::encodeLocales($record->draftLocales),
                'now' => $now,
                'first' => $now,
                'actor' => $actorId,
                'id' => $record->id,
                'version' => $record->version,
            ],
        );
        $this->assertWritten($written, $record);
        $this->reindex($published, $model, $schema, publishing: true);
        $this->notify(RecordChangeKind::Published, $published, $model, true);

        return $published;
    }

    /**
     * Removes the published version; the draft stays. Taking a record off
     * the site is a decision, not a change to review, so it is not pending;
     * a record with no published version to remove stays as it was. It is
     * refused, as `publish()`, when the stored draft is no longer the one
     * of `$record`, whose index it writes.
     *
     * @throws OperationConflict `changed`
     */
    public function unpublish(Record $record, Model $model, Schema $schema, string $actorId): Record
    {
        $draft = new Record($record->id, $record->modelId, $record->draft, null, $record->createdAt, $record->updatedAt, null, $record->draftLocales, null, $record->createdBy, $actorId, $record->firstPublishedAt, $record->position, $record->sample, $record->sampleEdited, version: $record->version);

        $written = $this->connection->execute(
            'UPDATE ' . $this->connection->table('records')
            . ' SET published = NULL, published_locales = NULL, ' . ($record->published === null ? '' : 'pending = 0, ') . 'published_at = NULL, published_updated_at = NULL, updated_by = :actor WHERE id = :id AND version = :version',
            ['actor' => $actorId, 'id' => $record->id, 'version' => $record->version],
        );
        $this->assertWritten($written, $record);
        $this->reindex($draft, $model, $schema);
        $this->notify(RecordChangeKind::Unpublished, $draft, $model, true);

        return $draft;
    }

    /**
     * Stores again whether each published record is pending, as `$schema`
     * reads its languages, after the project's languages changed: only
     * records whose versions store different languages can change, since
     * a language the project no longer has is not a change. Read a batch at
     * a time.
     */
    public function refreshPending(Schema $schema): void
    {
        $table = $this->connection->table('records');
        $binary = $this->connection->binaryCollation();
        $after = '';

        do {
            $rows = $this->connection->fetchAll(
                "SELECT * FROM {$table} WHERE published IS NOT NULL"
                . " AND COALESCE(published_locales, ''){$binary} <> COALESCE(draft_locales, ''){$binary}"
                . ' AND id > :after ORDER BY id LIMIT ' . self::BATCH,
                ['after' => $after],
            );

            foreach ($rows as $row) {
                $record = Record::fromRow($row);
                $after = $record->id;
                $this->connection->execute(
                    "UPDATE {$table} SET pending = :pending WHERE id = :id",
                    ['pending' => (int) $record->pending($schema), 'id' => $record->id],
                );
            }
        } while (count($rows) === self::BATCH);
    }

    /**
     * Places a record of `$model` right after `$after`, or first without
     * it, in the order of positions (ties newest first, as lists break
     * them): halfway between its new neighbours, or a step before the first
     * or after the last. When no whole number is left between them, the
     * model's records are numbered again a step apart, the record in its
     * new place. Neither version changes, nor when the record last changed;
     * observers hear of each record whose position changed, those around
     * it as renumbered (see `RecordChange`). The caller runs
     * it in a transaction, so a renumbering is all or nothing.
     */
    public function move(Record $record, Model $model, ?Record $after): Record
    {
        // Already right after `$after`: nothing changes, so nothing is told.
        if ($this->previousId($record) === $after?->id) {
            return $record;
        }

        $parameters = ['model' => $model->id, 'id' => $record->id];
        $condition = '';

        if ($after !== null) {
            $condition = ' AND (position > :after_position OR (position = :after_position AND id < :after_id))';
            $parameters += ['after_position' => $after->position, 'after_id' => $after->id];
        }

        $next = $this->connection->fetchAll(
            'SELECT position FROM ' . $this->connection->table('records')
            . " WHERE model_id = :model AND id <> :id{$condition} ORDER BY position, id DESC LIMIT 1",
            $parameters,
        )[0]['position'] ?? null;
        $next = is_numeric($next) ? (int) $next : null;

        $position = match (true) {
            $next === null => $after === null ? $record->position : $after->position + self::POSITION_STEP,
            $after === null => $next - self::POSITION_STEP,
            default => intdiv($after->position + $next, 2),
        };

        if ($after !== null && $next !== null && ($position <= $after->position || $position >= $next)) {
            $ids = array_values(array_diff($this->orderedIds($model->id, Sort::position()), [$record->id]));
            array_splice($ids, (int) array_search($after->id, $ids, true) + 1, 0, [$record->id]);
            $this->number($model, $ids, $record->id);

            return $this->find($record->id) ?? $record;
        }

        return $position === $record->position ? $record : $this->place($record, $model, $position);
    }

    /**
     * The ID of the record right before `$record` in its model's order of
     * positions (ties newest first), or null when it comes first.
     */
    private function previousId(Record $record): ?string
    {
        $previous = $this->connection->fetchValue(
            'SELECT id FROM ' . $this->connection->table('records')
            . ' WHERE model_id = :model AND id <> :id AND (position < :position OR (position = :position AND id > :id))'
            . ' ORDER BY position DESC, id LIMIT 1',
            ['model' => $record->modelId, 'id' => $record->id, 'position' => $record->position],
        );

        return is_string($previous) ? $previous : null;
    }

    /**
     * Numbers the records of `$model` a step apart in the order editors
     * saw them in, `$sort` (as `latest()` lists them), as a model switching
     * to a manual order does, so its records keep their places.
     */
    public function arrange(Model $model, ?Sort $sort): void
    {
        $this->number($model, $this->orderedIds($model->id, $sort));
    }

    /**
     * The IDs of every record of a model, as `latest()` lists them in `$sort`.
     *
     * @return list<string>
     */
    private function orderedIds(string $modelId, ?Sort $sort): array
    {
        $parameters = ['model' => $modelId];
        $order = $this->editorOrder($sort === null ? [] : [$sort], $parameters);
        $rows = $this->connection->fetchAll(
            'SELECT r.id FROM ' . $this->connection->table('records') . " r WHERE r.model_id = :model ORDER BY {$order}",
            $parameters,
        );

        return array_values(array_filter(array_column($rows, 'id'), is_string(...)));
    }

    /**
     * Gives the records `$ids`, in this order, positions a step apart,
     * writing only those that change, a batch at a time. Observers hear of
     * each as renumbered, except `$moved`, the record being moved, if any,
     * which they always hear of as moved, even when its number stays: its
     * place among the others changed.
     *
     * @param  list<string>  $ids
     */
    private function number(Model $model, array $ids, ?string $moved = null): void
    {
        $wanted = [];

        foreach ($ids as $index => $id) {
            $wanted[$id] = ($index + 1) * self::POSITION_STEP;
        }

        foreach (array_chunk(array_keys($wanted), self::BATCH) as $chunk) {
            foreach ($this->findMany($chunk) as $id => $record) {
                if ($record->position !== $wanted[$id] || $id === $moved) {
                    $this->place($record, $model, $wanted[$id], renumbered: $id !== $moved);
                }
            }
        }
    }

    private function place(Record $record, Model $model, int $position, bool $renumbered = false): Record
    {
        $placed = new Record($record->id, $record->modelId, $record->draft, $record->published, $record->createdAt, $record->updatedAt, $record->publishedAt, $record->draftLocales, $record->publishedLocales, $record->createdBy, $record->updatedBy, $record->firstPublishedAt, $position, $record->sample, $record->sampleEdited, $record->publishedUpdatedAt, $record->version);

        $this->connection->execute(
            'UPDATE ' . $this->connection->table('records') . ' SET position = :position WHERE id = :id',
            ['position' => $position, 'id' => $record->id],
        );
        $this->notify(RecordChangeKind::Moved, $placed, $model, $record->published !== null, $renumbered);

        return $placed;
    }

    /**
     * The highest position among a model's records, 0 without records.
     */
    private function lastPosition(string $modelId): int
    {
        $last = $this->connection->fetchValue(
            'SELECT MAX(position) FROM ' . $this->connection->table('records') . ' WHERE model_id = :model',
            ['model' => $modelId],
        );

        return is_numeric($last) ? (int) $last : 0;
    }

    public function delete(Record $record, Model $model): void
    {
        $this->clearIndex($record->id);
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('records') . ' WHERE id = :id',
            ['id' => $record->id],
        );
        $this->notify(RecordChangeKind::Deleted, $record, $model, $record->published !== null);
    }

    /**
     * @param  bool  $published  whether the published version changed
     */
    private function notify(RecordChangeKind $kind, Record $record, Model $model, bool $published, bool $renumbered = false, ?Record $before = null): void
    {
        $change = new RecordChange($kind, $record, $model, $published, $renumbered, $this->origin, $before);

        foreach ($this->observers as $observer) {
            $observer->recordChanged($change);
        }
    }

    /**
     * Rewrites the index rows of both versions of a record. A field whose
     * type is missing cannot be indexed, so its rows are kept as they are,
     * for when its type is back: those of the published version follow the
     * draft's when `$publishing`, and rows of a value or language the
     * record no longer holds are removed.
     */
    private function reindex(Record $record, Model $model, Schema $schema, bool $publishing = false): void
    {
        $locked = array_values(array_map(
            static fn(Field $field): string => $field->id,
            array_filter($model->fields, fn(Field $field): bool => ! $this->types->provides($field)),
        ));
        $this->clearIndex($record->id, $locked);
        $this->keepLockedRows($record, $model, $locked, $publishing);
        $insert = 'INSERT INTO ' . $this->connection->table('record_values')
            . ' (record_id, version, field_id, locale, position, text_value, number_value)'
            . ' VALUES (:record, :version, :field, :locale, :position, :text, :number)';

        foreach (Version::cases() as $version) {
            $values = $record->values($version) ?? [];

            foreach ($model->fields as $field) {
                $type = $this->types->find($field->type);

                if ($type === null || ! array_key_exists($field->id, $values)) {
                    continue;
                }

                $perLocale = $field->localized && is_array($values[$field->id]) ? $values[$field->id] : ['' => $values[$field->id]];

                foreach ($perLocale as $locale => $value) {
                    $rows = $type instanceof ContainsBlocks
                        ? array_map(IndexValue::text(...), $this->values->linkedIds($field, $value, $schema))
                        : $type->index($value, $field->settings);

                    foreach ($rows as $position => $indexed) {
                        $this->connection->execute($insert, [
                            'record' => $record->id,
                            'version' => $version->value,
                            'field' => $field->id,
                            'locale' => (string) $locale,
                            'position' => $position,
                            'text' => $indexed->text,
                            'number' => $indexed->number,
                        ]);
                    }
                }
            }
        }
    }

    /**
     * Removes the index rows of a record, but those of the fields in `$keep`.
     *
     * @param  list<string>  $keep  field IDs
     */
    private function clearIndex(string $recordId, array $keep = []): void
    {
        [$kept, $parameters] = self::list('field', $keep);
        $this->connection->execute(
            'DELETE FROM ' . $this->connection->table('record_values') . ' WHERE record_id = :id'
            . ($keep === [] ? '' : " AND field_id NOT IN ({$kept})"),
            ['id' => $recordId] + $parameters,
        );
    }

    /**
     * The kept index rows of the fields whose type is missing (`$locked`),
     * made to match the record: the published version takes the draft's
     * rows when `$publishing`, and each version loses the rows of a field
     * or language it holds no value for.
     *
     * @param  list<string>  $locked  field IDs
     */
    private function keepLockedRows(Record $record, Model $model, array $locked, bool $publishing): void
    {
        if ($locked === []) {
            return;
        }

        $table = $this->connection->table('record_values');
        [$fields, $parameters] = self::list('field', $locked);

        if ($publishing) {
            $this->connection->execute(
                "DELETE FROM {$table} WHERE record_id = :id AND version = :published AND field_id IN ({$fields})",
                ['id' => $record->id, 'published' => Version::Published->value] + $parameters,
            );
            $this->connection->execute(
                "INSERT INTO {$table} (record_id, version, field_id, locale, position, text_value, number_value)"
                . " SELECT record_id, :published, field_id, locale, position, text_value, number_value FROM {$table}"
                . " WHERE record_id = :id AND version = :draft AND field_id IN ({$fields})",
                ['id' => $record->id, 'published' => Version::Published->value, 'draft' => Version::Draft->value] + $parameters,
            );
        }

        foreach (Version::cases() as $version) {
            $values = $record->values($version) ?? [];

            foreach ($locked as $fieldId) {
                $field = $model->field($fieldId);
                $value = $values[$fieldId] ?? null;
                $held = match (true) {
                    $value === null => [],
                    $field?->localized === true && is_array($value) => array_map(strval(...), array_keys($value)),
                    default => [''],
                };
                [$locales, $localeParameters] = self::list('locale', $held);
                $this->connection->execute(
                    "DELETE FROM {$table} WHERE record_id = :id AND version = :version AND field_id = :field"
                    . ($held === [] ? '' : " AND locale NOT IN ({$locales})"),
                    ['id' => $record->id, 'version' => $version->value, 'field' => $fieldId] + $localeParameters,
                );
            }
        }
    }

    /**
     * The condition that the record is still published as `$record` was
     * read, or still unpublished; it names `:publication` when published.
     */
    private static function samePublication(Record $record): string
    {
        return $record->publishedUpdatedAt === null ? 'published_updated_at IS NULL' : 'published_updated_at = :publication';
    }

    /**
     * Refuses a write conditioned on the draft of `$record` that wrote no
     * row because another request changed the draft since. MySQL also
     * counts no row when the row is already as it would be, which is no
     * conflict.
     *
     * @throws OperationConflict `changed`
     */
    private function assertWritten(int $written, Record $record): void
    {
        if ($written === 0 && $this->currentVersion($record->id) !== $record->version) {
            throw new OperationConflict('changed');
        }
    }

    /**
     * The draft's version as it is now, not as the transaction first saw
     * the database, locked until the transaction ends (`FOR UPDATE` on
     * MySQL; on SQLite the transaction's write already serializes); null
     * when the record is gone.
     */
    private function currentVersion(string $id): ?int
    {
        $version = $this->connection->fetchValue(
            'SELECT version FROM ' . $this->connection->table('records') . ' WHERE id = :id'
            . ($this->connection->driver === DatabaseDriver::Mysql ? ' FOR UPDATE' : ''),
            ['id' => $id],
        );

        return is_numeric($version) ? (int) $version : null;
    }

    /**
     * Placeholders named after `$name` for a list of values, and their
     * parameters.
     *
     * @param  list<string>  $values
     * @return array{0: string, 1: array<string, string>}
     */
    private static function list(string $name, array $values): array
    {
        $parameters = [];

        foreach ($values as $index => $value) {
            $parameters["{$name}{$index}"] = $value;
        }

        return [implode(', ', array_map(static fn(string $key): string => ":{$key}", array_keys($parameters))), $parameters];
    }

    /**
     * `singleton_exists` when `$exception` is the unique index refusing a
     * second record of a singleton, which another request created since
     * this one found none; else `$exception` itself.
     */
    private static function singletonTaken(PDOException $exception, Model $model): OperationDenied|PDOException
    {
        return $model->kind === ModelKind::Singleton && (string) $exception->getCode() === self::DUPLICATE && str_contains($exception->getMessage(), 'singleton')
            ? new OperationDenied('singleton_exists')
            : $exception;
    }

    /**
     * The value of `singleton_model_id`: the model of a singleton's record,
     * which its unique index keeps to one record; NULL for any other.
     */
    private static function singletonOf(Model $model): ?string
    {
        return $model->kind === ModelKind::Singleton ? $model->id : null;
    }
}
