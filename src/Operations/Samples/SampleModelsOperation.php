<?php

declare(strict_types=1);

namespace Croon\Operations\Samples;

use Croon\Auth\ContentAction;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Records\RecordOperation;
use Croon\Operations\ResourceNotFound;
use Croon\Schema\Ids;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Validation\Input;

/**
 * An operation on the sample records of one model (`modelId`) or of every
 * model the actor may take its action on: `samples.delete` removes them,
 * `samples.keepAll` converts them into real content. Both read the same
 * input and choose the models the same way.
 */
abstract readonly class SampleModelsOperation extends RecordOperation
{
    public function parse(array $input): SampleModelsInput
    {
        if (($input['modelId'] ?? null) === null) {
            return new SampleModelsInput(null);
        }

        $reader = new Input($input);
        $modelId = $reader->matching('modelId', Ids::MODEL_PATTERN);
        $reader->validate();

        return new SampleModelsInput($modelId);
    }

    /**
     * The models whose sample records the call takes: the one named, once
     * the actor may take `$action` on its records, or every model they may.
     *
     * @return list<Model>
     *
     * @throws OperationDenied `forbidden` without `content.manage`, or without `$action` on the model named
     * @throws ResourceNotFound for a model that does not exist or the actor cannot read
     */
    protected static function sampleModels(SampleModelsInput $input, Schema $schema, OperationContext $context, ContentAction $action): array
    {
        self::assertManagesContent($context);
        $scope = $context->actor->access->scope;

        if ($input->modelId === null) {
            return array_values(array_filter(
                $schema->models(),
                static fn(Model $model): bool => $scope->reads($model->id) && $scope->allows($model->id, $action),
            ));
        }

        $model = $schema->model($input->modelId);

        if ($model === null || ! $scope->reads($model->id)) {
            throw new ResourceNotFound(sprintf('Model "%s" does not exist.', $input->modelId));
        }

        self::authorize($context, $model->id, $action);

        return [$model];
    }
}
