<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Content\ActorNames;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValues;
use Croon\Content\RecordView;
use Croon\Content\RecordWriteRules;
use Croon\Content\Scheduling\SchedulePresenter;
use Croon\Content\UniqueValues;
use Croon\Jobs\ConvertingModels;
use Croon\Media\AssetRepository;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\LiveSchema;
use Croon\Schema\Seeders\SeederFiles;

/**
 * A record (`id`) for editing: both versions, every language, who created
 * and last edited it, and its planned publication and unpublication
 * (`schedule`), or only the part `versions`, `fields`, and `locales` ask
 * for (see `RecordView`). Its model must be readable by the actor.
 * Those who manage the schema also learn whether it is marked as initial
 * data (`initialData`, see `SeederFiles`).
 */
final readonly class GetRecord extends RecordOperation
{
    protected const array AGENT_DEFAULTS = ['versions' => RecordView::DRAFT];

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
        private SeederFiles $seeders,
        private SchedulePresenter $schedulePresenter,
    ) {
        parent::__construct($schema, $records, $values, $types, $unique, $converting, $actors, $assets, $rules);
    }

    public function name(): string
    {
        return 'records.get';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Returns a record for editing: its draft and published versions in every language, or only the `versions`, `fields`, and `locales` asked for, who created and last edited it, and its planned publication and unpublication.',
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                ...self::viewShapes(),
            ]),
        );
    }

    public function parse(array $input): RecordIdInput
    {
        return self::recordId($input, view: true);
    }

    protected function reachesForms(): bool
    {
        return true;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordIdInput);
        [$record, $model, $schema] = $this->load($input->id, $context, ContentAction::Read);
        $answer = [
            ...$this->respond($record, $model, $schema, $context, view: $this->checkedView($input->view, $model)),
            'schedule' => $this->schedulePresenter->forRecord($record->id, $context->actor->can(Permission::ManageTokens)),
        ];

        return $context->actor->can(Permission::ManageSchema) ? $answer + ['initialData' => $this->seeders->has($record->id)] : $answer;
    }
}
