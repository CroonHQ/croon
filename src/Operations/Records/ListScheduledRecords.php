<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Auth\Permission;
use Croon\Content\ActorNames;
use Croon\Content\RecordRepository;
use Croon\Content\RecordTitle;
use Croon\Content\Scheduling\Schedule;
use Croon\Content\Scheduling\ScheduleRepository;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;
use Croon\Validation\Input;

/**
 * The publications and unpublications planned across the collections and
 * singletons the actor may publish, as Pending changes lists records:
 * failed ones first, then the soonest, `limit` (1–100, default 50) at a
 * time from `offset`, with `total`. Each comes with its record's ID,
 * title, and model, and the schedule as `records.get` shows it.
 */
final readonly class ListScheduledRecords implements Operation
{
    public function __construct(
        private LiveSchema $schema,
        private RecordRepository $records,
        private ScheduleRepository $schedules,
        private ActorNames $actors,
    ) {}

    public function name(): string
    {
        return 'records.scheduled';
    }

    public function permission(): Permission
    {
        return Permission::ManageContent;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the publications and unpublications planned across the models the actor may publish, failed ones first, then the soonest, with the total.',
            Shape::object([
                'limit' => Shape::integer('How many schedules to return. 50 by default.', 1, 100)->optional(),
                'offset' => Shape::integer('How many schedules to skip. 0 by default.', 0)->optional(),
            ]),
        );
    }

    public function parse(array $input): ScheduledRecordsInput
    {
        $reader = new Input($input);
        $limit = $reader->int('limit', default: 50, min: 1, max: 100);
        $offset = $reader->int('offset', default: 0, min: 0, max: PHP_INT_MAX);
        $reader->validate();

        return new ScheduledRecordsInput($limit, $offset);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ScheduledRecordsInput);
        $schema = $this->schema->load();
        $publishable = [];

        foreach ($schema->models() as $model) {
            if ($model->kind->holdsContent() && $context->actor->access->scope->allows($model->id, ContentAction::Publish)) {
                $publishable[$model->id] = $model;
            }
        }

        ['schedules' => $schedules, 'total' => $total] = $this->schedules->page(array_keys($publishable), $input->limit, $input->offset);
        $records = $this->records->findMany(array_map(static fn(Schedule $schedule): string => $schedule->recordId, $schedules));
        $names = $this->actors->find(
            array_map(static fn(Schedule $schedule): string => $schedule->actorId, $schedules),
            $context->actor->can(Permission::ManageTokens),
        );
        $rows = [];

        foreach ($schedules as $schedule) {
            $record = $records[$schedule->recordId] ?? null;
            $model = $publishable[$schedule->modelId];

            if ($record === null) {
                continue;
            }

            $rows[] = [
                'recordId' => $record->id,
                'model' => $model->apiKey,
                'modelId' => $model->id,
                'title' => RecordTitle::of($record, $model, $schema),
                ...$schedule->toArray($names[$schedule->actorId] ?? null),
            ];
        }

        return ['schedules' => $rows, 'total' => $total];
    }
}
