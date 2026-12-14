<?php

declare(strict_types=1);

namespace Croon\Example;

use Closure;
use Croon\Auth\Actor;
use Croon\Content\RecordRepository;
use Croon\Jobs\ConvertingModels;
use Croon\Media\AssetLibrary;
use Croon\Media\AssetQuery;
use Croon\Media\AssetRepository;
use Croon\Media\AssetUsage;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Project\ProjectSettingsEditor;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Migrations\MigrationStep;
use Croon\Schema\Migrations\MigrationWriter;
use Croon\Schema\Migrations\SchemaMigration;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Navigation;
use Croon\Schema\NavigationItem;
use Croon\Schema\NavigationItemKind;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Schema\SchemaState;
use Croon\Validation\ValidationFailed;

/**
 * Takes the example project (`ExampleProject`) out of an installation
 * that started with it: every record of its models, the models
 * themselves, blocks included, the images drawn for it that nothing else
 * uses, and its dashboard note if nobody rewrote it. An installation that
 * has no other model then goes back to the languages and the menu of one
 * installed empty.
 *
 * The models go as any model does: only while schema editing is open and
 * the files hold no changes not applied, never while a model outside the
 * example refers to one of them (`in_use`), and with the migration that
 * deletes their records on other installations of the project. Their
 * records go with them whoever wrote them, so removing records someone
 * made theirs (no longer samples: changed outside development,
 * kept as real content, or added; or samples someone other than their maker edited) needs the
 * project's name typed, as deleting a model with records needs its API
 * name.
 *
 * Records are deleted a batch at a time, as `records.delete` deletes
 * each, so a call fits a shared host's time limit: it is repeated until
 * it says it is done.
 */
final readonly class ExampleRemoval
{
    /** Records deleted in one call. */
    public const int BATCH = 100;

    public function __construct(
        private ExampleProject $project,
        private SchemaFiles $files,
        private SchemaState $state,
        private SchemaEditor $editor,
        private FieldTypes $types,
        private RecordRepository $records,
        private ConvertingModels $locks,
        private MigrationWriter $migrations,
        private AssetRepository $assets,
        private AssetLibrary $library,
        private AssetUsage $usage,
        private ProjectSettingsEditor $settings,
    ) {}

    /**
     * What this installation has of the example: its models that are
     * still here with how many records each holds, how many of those
     * records are no longer samples (`changed`) or are samples someone
     * else edited since (`edited`), how many of its images the media
     * library still has, and the fields of other models that refer to
     * its models, which keep it from being removed.
     *
     * @return array{models: list<array{id: string, apiKey: string, label: string, kind: string, records: int}>, records: int, changed: int, edited: int, assets: int, blockedBy: list<array{modelId: string, model: string, field: string}>}
     *
     * @throws SchemaInvalid when the schema files are invalid
     */
    public function status(): array
    {
        $schema = $this->files->load();
        $models = $this->models($schema);
        $samples = $this->records->sampleCounts();
        $listed = [];
        $records = 0;
        $kept = 0;
        $edited = 0;

        foreach ($models as $model) {
            $count = $model->kind === ModelKind::Block ? 0 : $this->records->countForModel($model->id);
            $listed[] = ['id' => $model->id, 'apiKey' => $model->apiKey, 'label' => $model->label, 'kind' => $model->kind->value, 'records' => $count];
            $records += $count;
            $kept += $samples[$model->id]['samples'] ?? 0;
            $edited += $samples[$model->id]['edited'] ?? 0;
        }

        return [
            'models' => $listed,
            'records' => $records,
            'changed' => $records - $kept,
            'edited' => $edited,
            'assets' => $models === [] ? 0 : count($this->assets->findMany(array_keys($this->project->pictures()))),
            'blockedBy' => array_map(
                static fn(array $reference): array => ['modelId' => $reference['model']->id, 'model' => $reference['model']->label, 'field' => $reference['field']->label],
                $this->outsideReferences($schema, $models),
            ),
        ];
    }

    /**
     * Deletes the next records of the example's models, and, once none is
     * left, removes the models, the images, and the note.
     *
     * @param  string|null  $confirm  the project's name, typed, needed while records that are not samples, or that someone else edited, would go
     * @return array{deleted: int, remaining: int, models: int, deletedAssets: int, done: bool}
     *
     * @throws OperationDenied `schema_locked`
     * @throws OperationConflict `no_example` when the installation does not have it, `changes_pending`, `in_use` (with the `fields` that refer to its models), `converting` while a job rewrites one of its models
     * @throws ValidationFailed `confirm` → `required`, `mismatch`
     * @throws SchemaInvalid when the schema files are invalid
     */
    public function remove(Actor $actor, ?string $confirm): array
    {
        $this->editor->assertOpen();
        $schema = $this->files->load();
        $models = $this->models($schema);

        if ($models === []) {
            throw new OperationConflict('no_example');
        }

        if (! $this->state->inSync($schema)) {
            throw new OperationConflict('changes_pending');
        }

        $status = $this->status();

        if ($status['blockedBy'] !== []) {
            throw new OperationConflict('in_use', ['fields' => $status['blockedBy']]);
        }

        if ($status['changed'] + $status['edited'] > 0 && $confirm !== $this->settings->get()->name) {
            throw new ValidationFailed(['confirm' => $confirm === null ? 'required' : 'mismatch']);
        }

        $deleted = $this->deleteRecords($models);
        $remaining = $status['records'] - $deleted;

        if ($remaining > 0) {
            return ['deleted' => $deleted, 'remaining' => $remaining, 'models' => 0, 'deletedAssets' => 0, 'done' => false];
        }

        $after = $this->removeModels($models, $actor);
        $deletedAssets = $this->deleteImages($after);

        if ($this->settings->get()->dashboardNote === $this->project->note()) {
            $this->settings->updateNote('', $actor->id);
        }

        return ['deleted' => $deleted, 'remaining' => 0, 'models' => count($models), 'deletedAssets' => $deletedAssets, 'done' => true];
    }

    /**
     * The example's models this schema still has.
     *
     * @return list<Model>
     */
    private function models(Schema $schema): array
    {
        return array_values(array_filter(array_map($schema->model(...), $this->project->modelIds())));
    }

    /**
     * Fields of models outside the example that refer to its models.
     *
     * @param  list<Model>  $models
     * @return list<array{model: Model, field: Field}>
     */
    private function outsideReferences(Schema $schema, array $models): array
    {
        $ids = array_column($models, 'id', 'id');
        $found = [];

        foreach ($models as $model) {
            foreach ($schema->referencesTo($model->id, $this->types) as $reference) {
                if (! isset($ids[$reference['model']->id])) {
                    $found[$reference['model']->id . '/' . $reference['field']->id] = $reference;
                }
            }
        }

        return array_values($found);
    }

    /**
     * Deletes up to a batch of the records of `$models`.
     *
     * @param  list<Model>  $models
     *
     * @throws OperationConflict `converting`
     */
    private function deleteRecords(array $models): int
    {
        $deleted = 0;

        foreach ($models as $model) {
            if ($model->kind === ModelKind::Block || $deleted >= self::BATCH) {
                continue;
            }

            $this->locks->beforeWrite($model->id);

            foreach ($this->records->batch($model->id, null, self::BATCH - $deleted) as $record) {
                $this->records->delete($record, $model);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Removes `$models` from the schema in one change, with the migration
     * that deletes their records elsewhere, and returns the schema left.
     *
     * @param  non-empty-list<Model>  $models
     *
     * @throws OperationConflict `in_use` when a model refers to them now, `no_example` when they are gone meanwhile
     */
    private function removeModels(array $models, Actor $actor): Schema
    {
        return $this->editor->change(function (Schema $schema) use ($models): Schema {
            $here = array_values(array_filter(array_map($schema->model(...), array_column($models, 'id'))));

            // Another call removed them while this one waited for the lock.
            if ($here === []) {
                throw new OperationConflict('no_example');
            }

            if ($this->outsideReferences($schema, $here) !== []) {
                throw new OperationConflict('in_use');
            }

            foreach ($here as $model) {
                $schema = $schema->withoutModel($model->id);
            }

            return $this->tidied($schema);
        }, alongside: function (Schema $before, Schema $after) use ($actor): ?Closure {
            $removed = array_values(array_filter($before->models(), static fn(Model $model): bool => $after->model($model->id) === null));

            if ($removed === []) {
                return null;
            }

            return $this->migrations->write(
                SchemaMigration::create(
                    $this->migrations->newId(),
                    'Remove the example project: its models and their records',
                    $before->hash(),
                    $after->hash(),
                    array_map(MigrationStep::deleteModel(...), $removed),
                ),
                null,
                ['type' => $actor->type->value, 'id' => $actor->id, 'name' => $actor->name],
                // Their records went in the calls before this one, as `records.delete` deletes each.
                array_map(static fn(Model $model): array => ['kind' => 'deleteModel', 'deleted' => 0], $removed),
            );
        });
    }

    /**
     * The schema once the example's models are gone: with no model left,
     * the one of an installation made empty; otherwise the same without
     * the example's menu folders that hold no model or link any more.
     */
    private function tidied(Schema $schema): Schema
    {
        if ($schema->models() === []) {
            return new Schema();
        }

        $navigation = $schema->storedNavigation();

        if ($navigation === null) {
            return $schema;
        }

        $folders = [];

        foreach ($this->project->schema()->storedNavigation()->items ?? [] as $item) {
            if ($item->kind === NavigationItemKind::Folder) {
                $folders[$item->id] = true;
            }
        }

        // The media library a dropped folder held goes back to its own place.
        return $schema->withNavigation(new Navigation(
            array_values(array_filter($navigation->items, static fn(NavigationItem $item): bool => ! isset($folders[$item->id]) || self::holdsMore($item))),
            $navigation->hidden,
        ));
    }

    /**
     * Whether a menu folder holds anything besides the media library and the forms.
     */
    private static function holdsMore(NavigationItem $folder): bool
    {
        return array_filter($folder->items, static fn(NavigationItem $item): bool => $item->kind !== NavigationItemKind::Media && $item->kind !== NavigationItemKind::Forms) !== [];
    }

    /**
     * Deletes the example's images that no record and no setting uses,
     * unless someone made one theirs: only those still sample files.
     */
    private function deleteImages(Schema $schema): int
    {
        $ids = array_keys($this->project->pictures());
        $unused = $this->assets->search((new AssetQuery(limit: max(1, count($ids)), ids: $ids, unused: true, samples: true))->withReferences($this->usage->references($schema)));

        foreach ($unused['assets'] as $asset) {
            $this->library->delete($asset);
        }

        return count($unused['assets']);
    }
}
