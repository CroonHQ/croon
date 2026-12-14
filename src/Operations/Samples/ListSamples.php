<?php

declare(strict_types=1);

namespace Croon\Operations\Samples;

use Croon\Auth\Permission;
use Croon\Config\Environment;
use Croon\Content\FieldValues;
use Croon\Content\RecordRepository;
use Croon\Media\AssetQuery;
use Croon\Media\AssetRepository;
use Croon\Media\AssetUsage;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\LiveSchema;

/**
 * How many sample records each model has, and how many of them are
 * published (what the dashboard warns about where sites are public) or
 * were edited by someone else since they were made (what removal would
 * take from them, told before it is confirmed), and how many records that
 * would stay link to them (`linked`, by model when only its samples go, and
 * for all when every sample does), for
 * the models the actor reads that have any (none for an actor without
 * `content.manage`, who reads no content); how many sample files the
 * media library has (`assets`, for an actor who manages media) and how
 * many of them nothing uses (`unusedAssets`, what removing samples would
 * take); and
 * whether this installation makes samples (`available`, in development
 * only), so the panel offers to make and to remove them where it can.
 */
final readonly class ListSamples implements Operation
{
    public function __construct(
        private LiveSchema $schema,
        private RecordRepository $records,
        private AssetRepository $assets,
        private AssetUsage $usage,
        private Environment $environment,
        private FieldTypes $types,
    ) {}

    public function name(): string
    {
        return 'samples.list';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'For each model with sample records, counts them, those published, those edited since by someone other than who made them, and the records that would link to nothing without them (`linked`; beside `models`, without the samples of every model). Also counts the sample files (`assets`) and those nothing uses (`unusedAssets`), and says whether samples can be made here (`available`: in development).',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $counts = $context->actor->can(Permission::ManageContent) ? $this->records->sampleCounts() : [];
        $schema = $this->schema->load();
        $scope = $context->actor->access->scope;
        $modelIds = [];

        foreach ($schema->models() as $model) {
            if (isset($counts[$model->id]) && $scope->reads($model->id)) {
                $modelIds[] = $model->id;
            }
        }

        $linked = $this->records->linkingToSamples($modelIds, (new FieldValues($this->types))->linkingFields($schema, $modelIds, $scope));
        $models = array_map(static fn(string $id): array => [
            'modelId' => $id,
            ...$counts[$id],
            'linked' => $linked['models'][$id] ?? 0,
        ], $modelIds);

        $media = $context->actor->can(Permission::ManageMedia);
        $unused = new AssetQuery(limit: 1, unused: true, samples: true);

        return [
            'available' => $this->environment === Environment::Development,
            'models' => $models,
            'linked' => $linked['all'],
            'assets' => $media ? $this->assets->countSamples() : 0,
            'unusedAssets' => $media ? $this->assets->search($unused->withReferences($this->usage->references($schema)))['total'] : 0,
        ];
    }
}
