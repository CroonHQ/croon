<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Field;
use Croon\Schema\Schema;
use Croon\Support\Lists;
use Croon\Validation\ValidationFailed;

/**
 * Sets the display order of a model's fields: `ids` lists every field ID
 * once, in the new order. Models with tabs or groups are ordered by their
 * layout instead, through `models.update`.
 */
final readonly class ReorderFields extends SchemaChange
{
    public function name(): string
    {
        return 'fields.reorder';
    }

    public function describe(): Description
    {
        return new Description(
            'Sets the display order of the fields of a model; refused with `has_layout` for models with tabs or groups, which `models.update` orders through their layout.',
            Shape::object([
                'modelId' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits.'),
                'ids' => Shape::list('Every field ID of the model once, in the new order.', Shape::string('ID of a field.')),
            ]),
        );
    }

    public function parse(array $input): SchemaInput
    {
        $parsed = SchemaInput::from($input, ['modelId' => SchemaInput::MODEL_ID]);

        if (Lists::uniqueStrings($parsed->data['ids'] ?? null) === null || array_diff(array_keys($parsed->data), ['ids']) !== []) {
            throw new ValidationFailed(['ids' => 'invalid']);
        }

        return $parsed;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SchemaInput);
        $ids = Lists::uniqueStrings($input->data['ids'] ?? null) ?? [];

        $this->editor->change(static function (Schema $schema) use ($input, $ids): Schema {
            $model = self::model($schema, $input->id('modelId'));

            if ($model->layout->hasSections()) {
                throw new ValidationFailed(['ids' => 'has_layout']);
            }

            $current = array_map(static fn(Field $field): string => $field->id, $model->fields);

            if (count($ids) !== count($current) || array_diff($ids, $current) !== []) {
                throw new ValidationFailed(['ids' => 'invalid']);
            }

            return $schema->withModel($model->withFields(array_map(
                static fn(string $id): Field => $model->field($id) ?? throw new ValidationFailed(['ids' => 'invalid']),
                $ids,
            )));
        });

        return ['ids' => $ids];
    }
}
