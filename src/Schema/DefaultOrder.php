<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\IndexKind;
use Croon\Schema\FieldTypes\ReferencesRecords;
use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * The order a collection's records are listed in when nobody asks for
 * another: by when they last changed (`updatedAt`), by their title
 * (`title`), or by a field whose values sort (by its ID, so renaming it
 * changes nothing), ascending or descending; or the order editors arrange
 * them in by hand (`manual`), which has no direction. The panel's record
 * list and the Content API use it; a model without it keeps their own
 * defaults.
 */
final readonly class DefaultOrder implements JsonSerializable
{
    public const string UPDATED = 'updatedAt';

    public const string TITLE = 'title';

    public const string MANUAL = 'manual';

    public function __construct(
        public string $by,
        public bool $descending,
    ) {}

    /**
     * Reads the order from decoded JSON (a schema file or operation input):
     * `{by, direction}`, where `by` is `updatedAt`, `title`, or the ID of a
     * field of `$model` that can be sorted and shown as a column, or
     * `{by: manual}`, which refuses a direction (`invalid`).
     *
     * @throws ValidationFailed keyed by JSON path, such as `defaultOrder.by`
     */
    public static function read(mixed $data, Model $model, FieldTypes $types): self
    {
        if (! is_array($data) || array_is_list($data)) {
            throw new ValidationFailed(['defaultOrder' => 'invalid']);
        }

        $errors = [];
        $by = $data['by'] ?? null;
        $direction = $data['direction'] ?? null;

        if (! is_string($by)) {
            $errors['defaultOrder.by'] = $by === null ? 'required' : 'invalid';
        } elseif ($by !== self::UPDATED && $by !== self::TITLE && $by !== self::MANUAL) {
            $field = $model->field($by);

            if ($field === null) {
                $errors['defaultOrder.by'] = 'unknown_field';
            } elseif ($types->provides($field) && ! self::sortable($field, $types)) {
                $errors['defaultOrder.by'] = 'invalid';
            }
        }

        if ($by === self::MANUAL) {
            // Records are where editors put them: there is nothing to reverse.
            if (array_key_exists('direction', $data)) {
                $errors['defaultOrder.direction'] = 'invalid';
            }
        } elseif (! in_array($direction, ['asc', 'desc'], true)) {
            $errors['defaultOrder.direction'] = $direction === null ? 'required' : 'invalid';
        }

        foreach (array_keys($data) as $key) {
            if (! in_array($key, ['by', 'direction'], true)) {
                $errors["defaultOrder.{$key}"] = 'unknown';
            }
        }

        if ($errors !== [] || ! is_string($by)) {
            throw new ValidationFailed($errors);
        }

        return new self($by, $direction === 'desc');
    }

    /**
     * Whether records can be put in order by a field: its values are
     * indexed, and short enough to read as a column, so the order means
     * something to people (not asset or record IDs, though relations can
     * be columns, which show the linked records' titles).
     */
    public static function sortable(Field $field, FieldTypes $types): bool
    {
        $type = $types->find($field->type);

        return $type !== null && ! $type instanceof ReferencesRecords && $type->indexKind() !== IndexKind::None && $type->canBeListColumn();
    }

    /**
     * Whether editors arrange the records by hand (`records.move`).
     */
    public function isManual(): bool
    {
        return $this->by === self::MANUAL;
    }

    /**
     * Whether the order is by the field `$id`.
     */
    public function uses(string $id): bool
    {
        return $this->by === $id;
    }

    /**
     * Canonical form: both keys, in this order, or only `by` for the
     * manual order.
     *
     * @return array{by: string, direction?: string}
     */
    public function toArray(): array
    {
        return $this->isManual() ? ['by' => $this->by] : ['by' => $this->by, 'direction' => $this->descending ? 'desc' : 'asc'];
    }

    /**
     * @return array{by: string, direction?: string}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
