<?php

declare(strict_types=1);

namespace Croon\Schema\Seeders;

use Croon\Config\SchemaEditing;
use Croon\Content\Record;
use Croon\Content\RecordChange;
use Croon\Content\RecordChangeKind;
use Croon\Content\RecordLocales;
use Croon\Content\RecordObserver;
use Croon\Content\RecordValues;
use Croon\Database\Connection;
use Croon\Media\AssetFolders;
use Croon\Media\AssetRepository;
use Croon\Media\MediaFiles;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Schema\Field;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Schema\SchemaLock;
use Croon\Schema\SchemaState;

/**
 * Keeps the seeder files of the records marked as initial data, in an
 * installation whose schema editing is open: marking a record writes its
 * file, with copies of the assets it uses, and unmarking removes it. As a
 * record observer it hears of every write to a record, from the panel and
 * agents alike since both go through the same operations, and while the
 * record is marked writes its file again (a save, a publication, a move, a
 * conversion, a sample kept) or removes it (a deletion), once the
 * transaction that wrote the record commits (`Connection::afterCommit()`), so a write that rolls
 * back never reaches the files. Files are written under the schema lock,
 * as the model files are. Installations whose editing is locked never
 * write seeders: they only run them.
 */
final readonly class SeederWriter implements RecordObserver
{
    public function __construct(
        private SeederFiles $files,
        private SchemaFiles $schemaFiles,
        private SchemaState $state,
        private LiveSchema $schema,
        private SchemaEditing $editing,
        private SchemaLock $lock,
        private AssetRepository $assets,
        private AssetFolders $folders,
        private MediaFiles $media,
        private RecordValues $values,
        private Connection $connection,
    ) {}

    /**
     * Marks a record as initial data: writes its seeder.
     *
     * @throws OperationDenied `schema_locked`
     * @throws OperationConflict `changes_pending`
     */
    public function mark(Record $record, Model $model): void
    {
        $this->whileEditable(fn() => $this->write($record, $model));
    }

    /**
     * Takes the mark off the record `$id`, whether or not this installation
     * has it: removes its seeder, and the asset files no other seeder uses.
     *
     * @throws OperationDenied `schema_locked`
     * @throws OperationConflict `changes_pending`
     */
    public function unmark(string $id): void
    {
        $this->whileEditable(fn() => $this->files->remove($id));
    }

    public function isMarked(string $recordId): bool
    {
        return $this->files->has($recordId);
    }

    public function recordChanged(RecordChange $change): void
    {
        if ($this->editing !== SchemaEditing::Open || $change->kind === RecordChangeKind::Created) {
            return;
        }

        if (! $this->files->has($change->record->id)) {
            return;
        }

        $this->connection->afterCommit(fn() => $this->lock->hold(function () use ($change): void {
            if ($change->kind === RecordChangeKind::Deleted) {
                $this->files->remove($change->record->id);
            } elseif ($this->files->has($change->record->id)) {
                $this->write($change->record, $change->model);
            }
        }));
    }

    /**
     * Writes the seeder of a record as it stands: the version sites see,
     * with its languages, its position, and the assets its values use.
     */
    private function write(Record $record, Model $model): void
    {
        $published = $record->published !== null;
        $values = $published ? $record->published ?? [] : $record->draft;
        $schema = $this->schema->load();
        $ids = [];
        $apiKeys = array_map(static fn(Field $field): string => $field->apiKey, $model->fields);

        foreach ($this->values->assets($model, $schema, $values, $apiKeys) as ['ids' => $found]) {
            foreach ($found as $id) {
                $ids[$id] = $id;
            }
        }

        $assets = [];
        $originals = [];

        foreach ($this->assets->findMany(array_values($ids)) as $asset) {
            $this->media->settle($asset);
            $assets[] = SeederAsset::of($asset, $this->folders->path($asset->folderId));
            $originals[$asset->id] = $this->media->originalPath($asset);
        }

        usort($assets, static fn(SeederAsset $a, SeederAsset $b): int => $a->id <=> $b->id);
        $locales = $published ? $record->publishedLocales : $record->draftLocales;

        $this->files->write(new Seeder(
            $record->id,
            Seeder::fileFor($model->apiKey, $record->id),
            $model->id,
            $published,
            RecordLocales::resolve($locales, $schema),
            $record->position,
            $values,
            $assets,
            $record->sample,
        ), $originals);
    }

    /**
     * Runs `$change` under the schema lock, as an edit of the schema: only
     * where editing is open, and while the files hold nothing that is not
     * applied.
     *
     * @param  callable(): void  $change
     *
     * @throws OperationDenied `schema_locked`
     * @throws OperationConflict `changes_pending`
     */
    private function whileEditable(callable $change): void
    {
        if ($this->editing !== SchemaEditing::Open) {
            throw new OperationDenied('schema_locked');
        }

        $this->lock->hold(function () use ($change): void {
            try {
                $inSync = $this->state->inSync($this->schemaFiles->load());
            } catch (SchemaInvalid) {
                $inSync = false;
            }

            if (! $inSync) {
                throw new OperationConflict('changes_pending');
            }

            $change();
        });
    }
}
