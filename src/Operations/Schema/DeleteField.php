<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\Field;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaReader;

/**
 * Removes a field from a model and its layout; a model named after it goes
 * back to the default record title, and a slug made from it no longer has a
 * source.
 */
final readonly class DeleteField extends SchemaChange implements Destructive
{
    public function __construct(
        SchemaEditor $editor,
        SchemaReader $reader,
        private SchemaFiles $files,
    ) {
        parent::__construct($editor, $reader);
    }

    public function name(): string
    {
        return 'fields.delete';
    }

    public function describe(): Description
    {
        return new Description(
            'Removes a field from a model and its layout; a record title or slug that used it falls back to the default. Refused when schema editing is locked.',
            Shape::object([
                'modelId' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits.'),
                'id' => Shape::string('ID of the field, `f_` followed by 12 lowercase letters or digits.'),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof SchemaInput);
        $model = self::model($this->files->load(), $input->id('modelId'));
        $field = self::field($model, $input->id('id'));

        return sprintf('delete the field “%s” (%s) of the model “%s”', $field->label, $field->apiKey, $model->label);
    }

    public function parse(array $input): SchemaInput
    {
        return SchemaInput::from($input, ['modelId' => SchemaInput::MODEL_ID, 'id' => SchemaInput::FIELD_ID]);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SchemaInput);

        $this->editor->change(function (Schema $schema) use ($input): Schema {
            $model = self::model($schema, $input->id('modelId'));

            self::field($model, $input->id('id'));

            return $schema->withModel($model->withoutField($input->id('id'), $this->reader->types()));
        });

        return ['deleted' => $input->id('id')];
    }

    /**
     * @throws ResourceNotFound
     */
    private static function field(Model $model, string $id): Field
    {
        return $model->field($id) ?? throw new ResourceNotFound(sprintf('Field "%s" does not exist.', $id));
    }
}
