<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Puts a record (`id`) in another place of its model's manual order:
 * right after the record `after`, or first with `after: null`. The key is
 * required, so a client that forgets it never moves a record to the top
 * by mistake. The order is one per model, shared by every language and by
 * drafts and published versions, so a move needs `edit` on the model and
 * never a new publication. A model whose default order is not manual
 * answers 409 `not_manual`; `after` must be another record of the same
 * model (`invalid`, `invalid_reference`).
 */
final readonly class MoveRecord extends RecordOperation
{
    public function name(): string
    {
        return 'records.move';
    }

    public function describe(): Description
    {
        return new Description(
            "Puts a record right after another record of the same model in the model's manual order, or first with `after` set to null. Refuses with `not_manual` when the model is not ordered by hand.",
            Shape::object([
                'id' => Shape::uuid('ID of the record to move.'),
                'after' => Shape::uuid('ID of the record it goes right after, or null for the first place; the key must be sent.')->nullable(),
            ]),
        );
    }

    public function parse(array $input): MoveRecordInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $after = $reader->uuid('after', required: false);
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        if (! array_key_exists('after', $input)) {
            $errors['after'] = 'required';
        } elseif ($after !== null && $after === $id) {
            $errors['after'] = 'invalid';
        }

        if ($errors !== [] || $id === null) {
            throw new ValidationFailed($errors);
        }

        return new MoveRecordInput($id, $after);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof MoveRecordInput);
        [$record, $model] = $this->load($input->id, $context, ContentAction::Edit);

        if ($model->defaultOrder?->isManual() !== true) {
            throw new OperationConflict('not_manual');
        }

        $after = $input->after === null ? null : $this->records->find($input->after);

        if ($input->after !== null && $after?->modelId !== $model->id) {
            throw new ValidationFailed(['after' => 'invalid_reference']);
        }

        $this->records->move($record, $model, $after);

        return ['id' => $record->id, 'after' => $after?->id];
    }
}
