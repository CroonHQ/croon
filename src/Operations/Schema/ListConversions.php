<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\Conversions\ConversionPlanner;
use Croon\Schema\ModelKind;
use Croon\Schema\SchemaFiles;

/**
 * The types a field (`modelId`, `id`) can be converted to, each with the
 * settings that fix its kind of value, so clients offer exactly what
 * `fields.convert` accepts.
 */
final readonly class ListConversions implements Operation
{
    public function __construct(
        private SchemaFiles $files,
        private ConversionPlanner $planner,
    ) {}

    public function name(): string
    {
        return 'fields.conversions';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the types a field can be converted to, each with the settings that fix its kind of value, as `fields.convert` accepts them.',
            Shape::object([
                'modelId' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits.'),
                'id' => Shape::string('ID of the field, `f_` followed by 12 lowercase letters or digits.'),
            ]),
        );
    }

    public function parse(array $input): SchemaInput
    {
        return SchemaInput::from($input, ['modelId' => SchemaInput::MODEL_ID, 'id' => SchemaInput::FIELD_ID]);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SchemaInput);
        $model = $this->files->load()->model($input->id('modelId'))
            ?? throw new ResourceNotFound(sprintf('Model "%s" does not exist.', $input->id('modelId')));
        $field = $model->field($input->id('id'))
            ?? throw new ResourceNotFound(sprintf('Field "%s" does not exist.', $input->id('id')));

        // Fields of blocks are not converted yet: their values live inside other records.
        return ['targets' => $model->kind === ModelKind::Block ? [] : $this->planner->targets($field)];
    }
}
