<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Closure;
use Croon\Content\RecordRepository;
use Croon\Content\UniqueValues;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\AlwaysAnswered;
use Croon\Schema\Migrations\MigrationStep;
use Croon\Schema\Migrations\MigrationWriter;
use Croon\Schema\Migrations\SchemaMigration;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaReader;
use Croon\Validation\ValidationFailed;

/**
 * Changes a field's properties. Its type cannot change here, nor its fixed
 * settings (such as the format of a long text), nor whether it is
 * translated once its model has records: they change the shape or meaning
 * of stored values and need an explicit conversion. Settings that take away
 * the field's editor move it to the first one they offer. `unique` can be turned on only
 * while no two records hold the same value; other new validations apply
 * from each record's next save.
 *
 * Turning translation on or off here, on a model without records, rewrites
 * nothing here, but other installations may have records: it writes a
 * `translateField` migration with the options a conversion takes by
 * default (on: the shared value goes to the primary language only; off:
 * the primary language's value is kept), recorded as run here.
 */
final readonly class UpdateField extends SchemaChange
{
    public function __construct(
        SchemaEditor $editor,
        SchemaReader $reader,
        private RecordRepository $records,
        private UniqueValues $unique,
        private MigrationWriter $migrations,
    ) {
        parent::__construct($editor, $reader);
    }

    public function name(): string
    {
        return 'fields.update';
    }

    public function describe(): Description
    {
        return new Description(
            'Changes the properties of a field and returns it; its type and fixed settings cannot change here (use `fields.convert`), nor `localized` once the model has records. Send only the properties to change.',
            Shape::object([
                'modelId' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits.'),
                'id' => Shape::string('ID of the field, `f_` followed by 12 lowercase letters or digits.'),
                ...array_map(static fn(Shape $property): Shape => $property->optional(), self::fieldProperties()),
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
        $updated = null;

        $this->editor->change(function (Schema $schema) use ($input, &$updated): Schema {
            $model = self::model($schema, $input->id('modelId'));
            $current = $model->field($input->id('id'))
                ?? throw new ResourceNotFound(sprintf('Field "%s" does not exist.', $input->id('id')));

            // A field whose type is missing is locked until its type is back; it can only be moved or deleted.
            if (! $this->reader->types()->provides($current)) {
                throw new ValidationFailed(['type' => 'missing']);
            }

            $immutable = $this->records->countForModel($model->id) > 0 ? ['type', 'localized'] : ['type'];
            $data = self::merge($current->toArray(), $input->data, $immutable);

            // A yes or no a schema file marks required, from before it could
            // not be, loses the mark with its next change.
            if (! array_key_exists('required', $input->data) && $this->reader->types()->find($current->type) instanceof AlwaysAnswered) {
                $data['required'] = false;
            }

            $updated = $this->reader->field($this->withValidEditor($data, $input->data));

            if ($updated->apiKey !== $current->apiKey) {
                self::assertFreeFieldName($updated->apiKey);
            }

            foreach ($this->reader->types()->find($updated->type)?->fixedSettings() ?? [] as $setting) {
                if (($updated->settings[$setting] ?? null) !== ($current->settings[$setting] ?? null)) {
                    throw new ValidationFailed(["settings.{$setting}" => 'fixed']);
                }
            }

            if ($updated->hasValidation('unique') && ! $current->hasValidation('unique') && $this->unique->hasDuplicates($model, $updated)) {
                throw new ValidationFailed(['validations.unique' => 'has_duplicates']);
            }

            return $schema->withModel($model->withField($updated));
        }, alongside: function (Schema $old, Schema $new) use ($input, $context): ?Closure {
            $before = $old->model($input->id('modelId'))?->field($input->id('id'));
            $model = $new->model($input->id('modelId'));
            $to = $model?->field($input->id('id'));

            if ($model !== null && $to !== null && $before !== null && $before->localized !== $to->localized) {
                return $this->migrations->write(
                    SchemaMigration::create(
                        $this->migrations->newId(),
                        sprintf('Turn translation %s for %s › %s', $to->localized ? 'on' : 'off', $model->label, $to->label),
                        $old->hash(),
                        $new->hash(),
                        [MigrationStep::translateField($model->id, $before->toArray(), $to, null, false)],
                    ),
                    null,
                    ['type' => $context->actor->type->value, 'id' => $context->actor->id, 'name' => $context->actor->name],
                    [['kind' => 'translateField', 'converted' => (object) []]],
                );
            }

            return null;
        });

        assert($updated instanceof Field);

        return ['field' => $updated];
    }

    /**
     * When new settings take away the editor the field uses and no
     * presentation is sent, the field falls back to the first editor its
     * type offers for those settings.
     *
     * @param  array<string, mixed>  $field  in file shape
     * @param  array<mixed>  $changes
     * @return array<string, mixed>
     */
    private function withValidEditor(array $field, array $changes): array
    {
        $type = $this->reader->types()->find(is_string($field['type'] ?? null) ? $field['type'] : '');
        $presentation = $field['presentation'] ?? null;

        if ($type === null || array_key_exists('presentation', $changes) || ! is_array($field['settings'] ?? null) || ! is_array($presentation)) {
            return $field;
        }

        try {
            $editors = $type->editors($type->normalizeSettings($field['settings']));
        } catch (ValidationFailed) {
            return $field;
        }

        if (! in_array($presentation['editor'] ?? null, $editors, true)) {
            $presentation['editor'] = $editors[0];
            $field['presentation'] = $presentation;
        }

        return $field;
    }
}
