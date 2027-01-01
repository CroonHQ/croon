<?php

declare(strict_types=1);

namespace Croon\Sync;

use Croon\Content\ContentReader;
use Croon\Content\Query\ContentQuery;
use Croon\Content\RecordRepository;
use Croon\Content\Versions;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * Answers the sync API: what a client must change to match the content it
 * may read, in one language, since its cursor. Without a cursor it lists
 * every record first (a full listing, in pages by ID), remembering the
 * change log's position when it started, then follows the log from there;
 * a record changed meanwhile is listed again, which is harmless since
 * entries say what a record is now, not what happened to it. Each entry is
 * an `upsert` with the record as the Content API serves it, or a `delete`
 * for a record no longer available (deleted, unpublished, or moved out of
 * the language); records of models the caller cannot read never appear.
 */
final readonly class SyncReader
{
    public const int DEFAULT_LIMIT = 100;

    public function __construct(
        private string $installationId,
        private ChangeLog $log,
        private RecordRepository $records,
        private FieldTypes $types,
    ) {}

    /**
     * A new cursor that starts with a full listing.
     */
    public function start(Schema $schema, string $locale, bool $preview): SyncCursor
    {
        return new SyncCursor($this->installationId, $this->log->epoch(), $this->log->lastPosition(), $schema->hash(), $locale, $preview, '');
    }

    /**
     * Whether the cursor cannot be followed: changes it has not seen were
     * pruned already, or it belongs to another installation or change log
     * (a restore), or points past the log's end.
     */
    public function expired(SyncCursor $cursor): bool
    {
        return $cursor->installationId !== $this->installationId
            || $cursor->epoch !== $this->log->epoch()
            || $cursor->position > $this->log->lastPosition()
            || $cursor->position < $this->log->prunedThrough();
    }

    /**
     * The next page of entries after `$cursor`. `$full` serves records,
     * else only what changed (`id` and `model`), and
     * `$placeholders` their images with their placeholders.
     *
     * @param  callable(Model): bool  $canRead
     * @return array{data: list<array<string, mixed>>, meta: array{cursor: string, hasMore: bool, schemaChanged: bool, snapshot: bool, locale: string}}
     */
    public function read(Schema $schema, SyncCursor $cursor, ContentReader $reader, callable $canRead, int $limit, bool $full, bool $placeholders): array
    {
        $models = [];

        foreach ($schema->models() as $model) {
            if ($model->kind->holdsContent() && $canRead($model)) {
                $models[$model->id] = $model;
            }
        }

        if ($cursor->inSnapshot()) {
            $ids = $this->records->idsAfter(array_keys($models), (string) $cursor->snapshotAfter, ! $cursor->preview, $limit);
            $done = count($ids) < $limit;
            $next = $done
                ? new SyncCursor($cursor->installationId, $cursor->epoch, $cursor->position, $schema->hash(), $cursor->locale, $cursor->preview)
                : new SyncCursor($cursor->installationId, $cursor->epoch, $cursor->position, $schema->hash(), $cursor->locale, $cursor->preview, (string) array_key_last($ids));
            $hasMore = ! $done || $this->log->lastPosition() > $cursor->position;
            $entries = array_values(array_filter(
                $this->entries($ids, $models, $schema, $cursor, $reader, $canRead, $full, $placeholders),
                static fn(array $entry): bool => $entry['type'] === 'upsert',
            ));
        } else {
            $changes = $this->log->after($cursor->position, $cursor->preview, $limit);
            $ids = [];

            // Later changes to a record replace earlier ones: an entry says
            // what the record is now, at the place of its last change.
            foreach ($changes as $change) {
                unset($ids[$change->recordId]);

                if (isset($models[$change->modelId])) {
                    $ids[$change->recordId] = $change->modelId;
                }
            }

            $last = $changes === [] ? $cursor->position : $changes[array_key_last($changes)]->position;
            $next = new SyncCursor($cursor->installationId, $cursor->epoch, $last, $schema->hash(), $cursor->locale, $cursor->preview);
            $hasMore = count($changes) === $limit;
            $entries = $this->entries($ids, $models, $schema, $cursor, $reader, $canRead, $full, $placeholders);
        }

        return [
            'data' => $entries,
            'meta' => [
                'cursor' => $next->encode(),
                'hasMore' => $hasMore,
                'schemaChanged' => $cursor->schemaHash !== $schema->hash(),
                'snapshot' => $cursor->inSnapshot(),
                'locale' => $cursor->locale,
            ],
        ];
    }

    /**
     * Entries for records by ID, in the order given: `upsert` for those
     * available in the cursor's language and version, `delete` for others.
     *
     * @param  array<string, string>  $ids  model ID by record ID
     * @param  array<string, Model>  $models  readable models by ID
     * @param  callable(Model): bool  $canRead
     * @return list<array<string, mixed>>
     */
    private function entries(array $ids, array $models, Schema $schema, SyncCursor $cursor, ContentReader $reader, callable $canRead, bool $full, bool $placeholders): array
    {
        $byModel = [];

        foreach ($ids as $id => $modelId) {
            $byModel[$modelId][] = $id;
        }

        $available = [];

        foreach ($byModel as $modelId => $modelIds) {
            $model = $models[$modelId];
            $query = ContentQuery::parse([
                'locale' => $cursor->locale,
                'preview' => $cursor->preview ? 'true' : 'false',
                'placeholders' => $placeholders ? 'true' : 'false',
                'limit' => (string) ContentQuery::MAXIMUM_LIMIT,
                'filter' => ['id' => ['in' => implode(',', $modelIds)]],
            ], $model, $schema, $this->types);

            foreach ($reader->list($model, $schema, $query, $cursor->preview ? Versions::drafts() : Versions::published(), $canRead)['data'] as $record) {
                if (is_string($record['id'] ?? null)) {
                    $available[$record['id']] = $record;
                }
            }
        }

        $entries = [];

        foreach ($ids as $id => $modelId) {
            $entry = ['id' => $id, 'model' => $models[$modelId]->apiKey];
            $record = $available[$id] ?? null;

            $entries[] = $record === null
                ? ['type' => 'delete', ...$entry]
                : ['type' => 'upsert', ...$entry, ...($full ? ['record' => $record] : [])];
        }

        return $entries;
    }
}
