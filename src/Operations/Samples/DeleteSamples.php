<?php

declare(strict_types=1);

namespace Croon\Operations\Samples;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Content\ActorNames;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValues;
use Croon\Content\RecordWriteRules;
use Croon\Content\UniqueValues;
use Croon\Jobs\ConvertingModels;
use Croon\Media\Asset;
use Croon\Media\AssetLibrary;
use Croon\Media\AssetQuery;
use Croon\Media\AssetRepository;
use Croon\Media\AssetSort;
use Croon\Media\AssetUsage;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * Deletes the sample records of a model (`modelId`), or of every model
 * the actor may delete records in, as `records.delete` deletes each;
 * a sample someone saved outside development or kept as real content is
 * no longer one, so it stays (see `RecordRepository::saveDraft()` and
 * `keep()`). It works a batch at a
 * time, so it fits a shared host's time limit: the answer says how many
 * are `remaining`, and the call is repeated until none are. It runs in
 * every environment, so samples left for the client can be removed
 * where they arrived. After the records, it deletes the sample files of
 * the media library that nothing uses any more (the images drawn for
 * samples, files uploaded as samples), for an actor who manages media;
 * one a record or a setting still uses stays.
 */
final readonly class DeleteSamples extends SampleModelsOperation implements Destructive
{
    /** Records deleted in one call. */
    public const int BATCH = 100;

    public function __construct(
        LiveSchema $schema,
        RecordRepository $records,
        RecordValues $values,
        FieldTypes $types,
        UniqueValues $unique,
        ConvertingModels $converting,
        ActorNames $actors,
        AssetRepository $assets,
        RecordWriteRules $rules,
        private AssetLibrary $library,
        private AssetUsage $usage,
    ) {
        parent::__construct($schema, $records, $values, $types, $unique, $converting, $actors, $assets, $rules);
    }

    public function name(): string
    {
        return 'samples.delete';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes the sample records of a model, or of every model, then the sample files of the media library nothing uses any more, up to 100 per call: repeat it while `remaining` is above 0. Relations that pointed at them are left as they are.',
            Shape::object([
                'modelId' => Shape::string('ID of the model whose sample records are deleted; those of every model when left out.')->optional(),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof SampleModelsInput);
        $schema = $this->schema->load();
        $models = self::sampleModels($input, $schema, $context, ContentAction::Delete);
        $counts = array_intersect_key($this->records->sampleCounts(), array_column($models, null, 'id'));
        $edited = array_sum(array_column($counts, 'edited'));
        $count = array_sum(array_column($counts, 'samples')) . ($edited > 0 ? sprintf(', %d of them changed by someone else after they were made', $edited) : '');

        $files = $context->actor->can(Permission::ManageMedia) ? ', and the sample files nothing else uses' : '';

        return $input->modelId === null
            ? sprintf('delete every sample record (%s)%s', $count, $files)
            : sprintf('delete the sample records of %s (%s)%s', $models[0]->label, $count, $files);
    }


    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SampleModelsInput);
        $schema = $this->schema->load();
        $models = array_column(self::sampleModels($input, $schema, $context, ContentAction::Delete), null, 'id');
        $deleted = 0;

        foreach ($this->records->samples(array_keys($models), self::BATCH) as $record) {
            $this->assertWritable($record->modelId);
            $this->records->delete($record, $models[$record->modelId]);
            $deleted++;
        }

        $deletedAssets = 0;
        $unusedAssets = 0;

        if ($context->actor->can(Permission::ManageMedia)) {
            $unused = $this->unusedSamples($schema, max(1, self::BATCH - $deleted));
            $unusedAssets = $unused['total'];

            foreach ($deleted < self::BATCH ? $unused['assets'] : [] as $asset) {
                $this->library->delete($asset);
                $deletedAssets++;
            }
        }

        return [
            'deleted' => $deleted,
            'deletedAssets' => $deletedAssets,
            'remaining' => $this->count(array_values($models)) + $unusedAssets - $deletedAssets,
        ];
    }

    /**
     * Up to `$limit` sample assets that no record and no setting uses,
     * and how many there are.
     *
     * @return array{assets: list<Asset>, total: int}
     */
    private function unusedSamples(Schema $schema, int $limit): array
    {
        return $this->assets->search((new AssetQuery(sort: AssetSort::Oldest, limit: $limit, unused: true, samples: true))->withReferences($this->usage->references($schema)));
    }


    /**
     * How many sample records these models have.
     *
     * @param  list<Model>  $models
     */
    private function count(array $models): int
    {
        return array_sum(array_column(array_intersect_key($this->records->sampleCounts(), array_column($models, null, 'id')), 'samples'));
    }
}
