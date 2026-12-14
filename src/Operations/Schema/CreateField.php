<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Ids;
use Croon\Schema\Schema;
use Croon\Validation\ValidationFailed;

/**
 * Adds a field to a model (`modelId`), at the end or at `position`; in a
 * model with tabs or groups, inside the tab or group `section` (or at the
 * top level), with `position` counted inside it. The other properties have
 * the shape of a field in the schema files.
 */
final readonly class CreateField extends SchemaChange
{
    public function name(): string
    {
        return 'fields.create';
    }

    public function describe(): Description
    {
        return new Description(
            'Adds a field to a model and returns it; its ID is generated. Refused when schema editing is locked.',
            Shape::object([
                'modelId' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits.'),
                'position' => Shape::integer('Place of the field, counted inside the section when one is given; the end by default.', minimum: 0)->optional(),
                'section' => Shape::string('ID of the tab or group of the layout of the model to put the field in, `s_` followed by 12 lowercase letters or digits; the top level by default.')->optional(),
                ...self::fieldProperties(),
            ]),
        );
    }

    public function parse(array $input): CreateFieldInput
    {
        $section = $input['section'] ?? null;
        unset($input['section']);

        if ($section !== null && (! is_string($section) || preg_match(Ids::SECTION_PATTERN, $section) !== 1)) {
            throw new ValidationFailed(['section' => 'invalid']);
        }

        $parsed = SchemaInput::from($input, ['modelId' => SchemaInput::MODEL_ID], acceptsPosition: true);

        if (array_key_exists('id', $parsed->data)) {
            throw new ValidationFailed(['id' => 'unknown']);
        }

        $field = $this->reader->field(['id' => Ids::field()] + $parsed->data);
        self::assertFreeFieldName($field->apiKey);

        return new CreateFieldInput(
            $parsed->id('modelId'),
            $field,
            $parsed->position,
            $section,
        );
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof CreateFieldInput);

        $this->editor->change(static fn(Schema $schema): Schema => $schema->withModel(
            self::model($schema, $input->modelId)->withField($input->field, $input->position, $input->section),
        ));

        return ['field' => $input->field];
    }
}
