<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Content\Scheduling\ScheduleAction;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * Cancels a record's (`id`) planned publication or unpublication
 * (`action`: `publish` or `unpublish`), or both without it, failed ones
 * too. Needs the publish action on the model, as planning does.
 */
final readonly class UnscheduleRecord extends ScheduleOperation
{
    public function name(): string
    {
        return 'records.unschedule';
    }

    public function describe(): Description
    {
        return new Description(
            "Cancels a record's planned publication or unpublication, or both when `action` is left out, failed ones too.",
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                'action' => Shape::enum('Which planned action to cancel; both when left out.', ['publish', 'unpublish'])->optional(),
            ]),
        );
    }

    public function parse(array $input): UnscheduleRecordInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $action = array_key_exists('action', $input) ? $reader->enum('action', ScheduleAction::class) : null;
        $reader->validate();

        return new UnscheduleRecordInput((string) $id, $action);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UnscheduleRecordInput);
        [$record] = $this->loadPublishable($input->id, $context);
        $this->schedules->cancel($record->id, $input->action);

        return $this->respondSchedule($record->id, $context);
    }
}
