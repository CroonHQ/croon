<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\Permission;
use Croon\Operations\Operation;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\ApiName;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaReader;
use Croon\Validation\ValidationFailed;

/**
 * Base of the operations that change models and fields: they need the
 * schema permission, change data, and go through the schema editor.
 */
abstract readonly class SchemaChange implements Operation
{
    public function __construct(
        protected SchemaEditor $editor,
        protected SchemaReader $reader,
    ) {}

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return true;
    }

    /**
     * The properties of a field in file shape, as `fields.create` takes them.
     *
     * @return array<string, Shape>
     */
    protected static function fieldProperties(): array
    {
        return [
            'type' => Shape::string('API name of the field type; see https://croon.dev/docs/field-types.'),
            'apiKey' => Shape::string('API name of the field, unique in its model.'),
            'label' => Shape::string('Name shown in the panel.'),
            'required' => Shape::boolean('Whether a value is required. False by default.')->optional(),
            'localized' => Shape::boolean('Whether the value is translated. False by default.')->optional(),
            'default' => Shape::any('Value of a new record; its shape depends on the type, see https://croon.dev/docs/field-types.')->optional(),
            'settings' => Shape::any('Settings of the type; see https://croon.dev/docs/field-types.')->optional(),
            'validations' => Shape::any('Validations of the value; see https://croon.dev/docs/field-types.')->optional(),
            'presentation' => Shape::any('Editor and help text of the field; see https://croon.dev/docs/field-types.')->optional(),
            'condition' => Shape::any('When the field shows: `{field, values}`, the ID of another field of the model and the values that show it, or null to always show it; read only with an interpreter of conditions (Pro). See https://croon.dev/docs/models.')->optional(),
            'generation' => Shape::any('How the value of a text, long text, or SEO field of a collection or singleton may be generated from other fields of the record: `{fields, instruction, limit}`, the IDs of the fields it starts from, the instruction to follow, and the most characters (optional, never for SEO), or null for not generated; read only by a package (Pro). See https://croon.dev/docs/ai.')->optional(),
        ];
    }

    /**
     * @throws ResourceNotFound
     */
    protected static function model(Schema $schema, string $id): Model
    {
        return $schema->model($id) ?? throw new ResourceNotFound(sprintf('Model "%s" does not exist.', $id));
    }

    /**
     * Refuses a new field, or a new name of one, called as the Content API
     * calls a record's dates and place.
     *
     * @throws ValidationFailed `apiKey: reserved`
     */
    protected static function assertFreeFieldName(string $apiKey): void
    {
        if (ApiName::isReservedForNewField($apiKey)) {
            throw new ValidationFailed(['apiKey' => 'reserved']);
        }
    }

    /**
     * Refuses a new model, or a new name of one, whose schema file could
     * not exist on Windows.
     *
     * @throws ValidationFailed `apiKey: reserved`
     */
    protected static function assertFreeModelName(string $apiKey): void
    {
        if (ApiName::isReservedForNewModel($apiKey)) {
            throw new ValidationFailed(['apiKey' => 'reserved']);
        }
    }

    /**
     * Applies `$changes` to `$current` (a model or field in file shape),
     * refusing keys that may not change after creation.
     *
     * @param  array<string, mixed>  $current
     * @param  array<mixed>  $changes
     * @param  list<string>  $immutable
     * @return array<string, mixed>
     *
     * @throws ValidationFailed
     */
    protected static function merge(array $current, array $changes, array $immutable): array
    {
        $errors = [];

        foreach ($immutable as $key) {
            if (array_key_exists($key, $changes) && $changes[$key] !== $current[$key]) {
                $errors[$key] = 'immutable';
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        foreach ($changes as $key => $value) {
            $current[(string) $key] = $value;
        }

        return $current;
    }
}
