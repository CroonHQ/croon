<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Content\Scheduling\ScheduleAction;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Plans a record's (`id`) publication (`publishAt`) and unpublication
 * (`unpublishAt`) for a time, in ISO 8601 with its offset (`Z` for UTC),
 * stored in UTC; null cancels that one, and a key left out keeps it. Times
 * must be in the future (`past`), and an unpublication after the planned
 * publication (`before_publish`); a record that is not published and has
 * no publication planned cannot be unpublished (`not_published`). A new
 * time replaces the one planned, and clears its failure. When the time
 * comes, the scheduler publishes the draft as it is then, for the actor
 * who planned it (see `ScheduleRunner`).
 */
final readonly class ScheduleRecord extends ScheduleOperation
{
    private const string TIME_PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/D';

    public function name(): string
    {
        return 'records.schedule';
    }

    public function describe(): Description
    {
        return new Description(
            "Plans a record's publication and unpublication for a future time, or cancels one with null; a key left out keeps it. At least one of `publishAt` and `unpublishAt` must be sent.",
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                'publishAt' => Shape::dateTime('When to publish the draft, in the future, with its offset (`Z` for UTC); null cancels the planned publication.')->nullable()->optional(),
                'unpublishAt' => Shape::dateTime('When to take the record off the site, after the planned publication; null cancels the planned unpublication.')->nullable()->optional(),
            ]),
        );
    }

    public function parse(array $input): ScheduleRecordInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        $times = [];

        foreach (['publishAt', 'unpublishAt'] as $key) {
            $times[$key] = array_key_exists($key, $input) ? self::time($input[$key]) : null;

            if ($times[$key] === false) {
                $errors[$key] = 'invalid';
            }
        }

        foreach (array_keys($input) as $key) {
            if (! in_array($key, ['id', 'publishAt', 'unpublishAt'], true)) {
                $errors[(string) $key] = 'unknown';
            }
        }

        if (! array_key_exists('publishAt', $input) && ! array_key_exists('unpublishAt', $input)) {
            $errors['publishAt'] = 'required';
        }

        if ($errors !== [] || $times['publishAt'] === false || $times['unpublishAt'] === false) {
            throw new ValidationFailed($errors);
        }

        return new ScheduleRecordInput(
            (string) $id,
            array_key_exists('publishAt', $input),
            $times['publishAt'],
            array_key_exists('unpublishAt', $input),
            $times['unpublishAt'],
        );
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ScheduleRecordInput);
        [$record, $model] = $this->loadPublishable($input->id, $context);
        $planned = $this->schedules->forRecord($record->id);
        $stored = static fn(ScheduleAction $action): ?DateTimeImmutable => isset($planned[$action->value])
            ? new DateTimeImmutable($planned[$action->value]->dueAt, new DateTimeZone('UTC'))
            : null;
        $publishAt = $input->setsPublish ? $input->publishAt : $stored(ScheduleAction::Publish);
        $unpublishAt = $input->setsUnpublish ? $input->unpublishAt : $stored(ScheduleAction::Unpublish);
        $errors = [];

        foreach (['publishAt' => $input->setsPublish ? $input->publishAt : null, 'unpublishAt' => $input->setsUnpublish ? $input->unpublishAt : null] as $key => $time) {
            if ($time !== null && $time <= $context->now) {
                $errors[$key] = 'past';
            }
        }

        if ($input->setsUnpublish && $input->unpublishAt !== null && ! isset($errors['unpublishAt'])) {
            if ($publishAt !== null && $input->unpublishAt <= $publishAt) {
                $errors['unpublishAt'] = 'before_publish';
            } elseif ($publishAt === null && $record->published === null) {
                $errors['unpublishAt'] = 'not_published';
            }
        }

        if ($input->setsPublish && $publishAt !== null && $unpublishAt !== null && ! $input->setsUnpublish && $unpublishAt <= $publishAt) {
            $errors['publishAt'] = 'after_unpublish';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        foreach ([ScheduleAction::Publish->value => [$input->setsPublish, $input->publishAt], ScheduleAction::Unpublish->value => [$input->setsUnpublish, $input->unpublishAt]] as $action => [$sets, $at]) {
            if (! $sets) {
                continue;
            }

            if ($at === null) {
                $this->schedules->cancel($record->id, ScheduleAction::from($action));
            } else {
                $this->schedules->set($record->id, $model->id, ScheduleAction::from($action), $at, $context->actor->type, $context->actor->id);
            }
        }

        return $this->respondSchedule($record->id, $context);
    }

    /**
     * A time sent: null, a moment in UTC, or false when it is not one,
     * such as a day the calendar does not have (`2026-02-30`), which PHP
     * would otherwise carry over into the next month.
     */
    private static function time(mixed $value): DateTimeImmutable|false|null
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || preg_match(self::TIME_PATTERN, $value) !== 1) {
            return false;
        }

        try {
            $time = new DateTimeImmutable($value);
        } catch (Exception) {
            return false;
        }

        $written = substr($value, 0, strlen($value) >= 19 && $value[16] === ':' ? 19 : 16);

        if ($time->format(strlen($written) === 19 ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i') !== $written) {
            return false;
        }

        return $time->setTimezone(new DateTimeZone('UTC'));
    }
}
