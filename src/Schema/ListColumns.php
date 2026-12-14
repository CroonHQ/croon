<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * The columns a model's record list shows, chosen by its developers: the
 * fields after the record title, in order, and whether the built-in
 * columns show (the languages a record is written in, its status, and when
 * it last changed). A model without them gets the panel's automatic columns.
 * A form's list may show any of its fields, since a submission is read
 * there; other models show only fields whose values are short (`fits`).
 */
final readonly class ListColumns implements JsonSerializable
{
    /**
     * @param  list<string>  $fields  field IDs, in column order
     */
    public function __construct(
        public array $fields = [],
        public bool $languages = true,
        public bool $status = true,
        public bool $updated = true,
    ) {}

    /**
     * Reads the columns from decoded JSON (a schema file or operation
     * input): fields of `$model`, each once, of types that can be columns.
     *
     * @throws ValidationFailed keyed by JSON path, such as `listColumns.fields.1`
     */
    public static function read(mixed $data, Model $model, FieldTypes $types): self
    {
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new ValidationFailed(['listColumns' => 'invalid']);
        }

        $errors = [];
        $fields = $data['fields'] ?? [];
        $ids = [];

        if (! is_array($fields) || ! array_is_list($fields)) {
            $errors['listColumns.fields'] = 'invalid';
            $fields = [];
        }

        foreach ($fields as $index => $id) {
            $field = is_string($id) ? $model->field($id) : null;

            if ($field === null) {
                $errors["listColumns.fields.{$index}"] = is_string($id) ? 'unknown_field' : 'invalid';
            } elseif (in_array($field->id, $ids, true)) {
                $errors["listColumns.fields.{$index}"] = 'duplicate';
            } elseif ($types->provides($field) && ! self::fits($model, $types->find($field->type))) {
                $errors["listColumns.fields.{$index}"] = 'invalid';
            } else {
                $ids[] = $field->id;
            }
        }

        $flags = [];

        foreach (['languages', 'status', 'updated'] as $key) {
            $flags[$key] = $data[$key] ?? true;

            if (! is_bool($flags[$key])) {
                $errors["listColumns.{$key}"] = 'invalid';
            }
        }

        foreach (array_keys($data) as $key) {
            if (! in_array($key, ['fields', 'languages', 'status', 'updated'], true)) {
                $errors["listColumns.{$key}"] = 'unknown';
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self($ids, $flags['languages'] === true, $flags['status'] === true, $flags['updated'] === true);
    }

    /**
     * Whether a field of `$type` may be a column of `$model`'s list: any
     * field of a form, whose fields all fit a submission's list; in other
     * models, one whose values are short enough (`canBeListColumn`). A
     * type that is not loaded never fits. The one place this is decided.
     */
    public static function fits(Model $model, ?FieldType $type): bool
    {
        return $type !== null && ($model->kind->holdsSubmissions() || $type->canBeListColumn());
    }

    /**
     * The columns without field `$id`, as when it is deleted or can no
     * longer be a column.
     */
    public function without(string $id): self
    {
        return new self(array_values(array_diff($this->fields, [$id])), $this->languages, $this->status, $this->updated);
    }

    /**
     * Canonical form, always every key, in this order.
     *
     * @return array{fields: list<string>, languages: bool, status: bool, updated: bool}
     */
    public function toArray(): array
    {
        return ['fields' => $this->fields, 'languages' => $this->languages, 'status' => $this->status, 'updated' => $this->updated];
    }

    /**
     * @return array{fields: list<string>, languages: bool, status: bool, updated: bool}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
