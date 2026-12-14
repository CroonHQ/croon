<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Content\ActorNames;
use Croon\Content\Record;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValues;
use Croon\Content\RecordWriteRules;
use Croon\Content\Scheduling\SchedulePresenter;
use Croon\Content\Scheduling\ScheduleRepository;
use Croon\Content\UniqueValues;
use Croon\Jobs\ConvertingModels;
use Croon\Media\AssetRepository;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;

/**
 * Base of the operations that plan or cancel a record's publication: they
 * need the publish action on its model, as publishing by hand does, and
 * answer with the record's `schedule`. Planning is no write to the record,
 * so it goes on while the model's values are converted; the publication
 * itself waits for the conversion to end.
 */
abstract readonly class ScheduleOperation extends RecordOperation
{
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
        protected ScheduleRepository $schedules,
        protected SchedulePresenter $schedulePresenter,
    ) {
        parent::__construct($schema, $records, $values, $types, $unique, $converting, $actors, $assets, $rules);
    }

    /**
     * The record and its model, once the actor may publish it.
     *
     * @return array{0: Record, 1: Model}
     *
     * @throws ResourceNotFound
     * @throws OperationDenied
     */
    protected function loadPublishable(string $id, OperationContext $context): array
    {
        [$record, $model] = $this->load($id, $context, ContentAction::Read);
        self::authorize($context, $model->id, ContentAction::Publish);
        self::assertContent($model);

        return [$record, $model];
    }

    /**
     * @return array{schedule: array{publish: array<string, mixed>|null, unpublish: array<string, mixed>|null}}
     */
    protected function respondSchedule(string $recordId, OperationContext $context): array
    {
        return ['schedule' => $this->schedulePresenter->forRecord($recordId, $context->actor->can(Permission::ManageTokens))];
    }
}
