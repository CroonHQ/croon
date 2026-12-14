<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Schema\Field;
use Croon\Schema\FieldTypes\ContainsBlocks;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\NamesCopies;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Support\Uuid;

/**
 * The values a copy of a record starts with (`records.duplicate`): those
 * of its draft in the languages it is written in, but for what two
 * records cannot share. Blocks get IDs of their own, at any depth. The
 * value of a `unique` field is named as a copy by its type (`NamesCopies`)
 * until no other record holds it, and left out when the type cannot name
 * copies or the field's rules refuse the name. Relations and media keep
 * pointing at the same records and files.
 */
final readonly class RecordCopy
{
    private const int ATTEMPTS = 50;

    public function __construct(
        private FieldTypes $types,
        private UniqueValues $unique,
    ) {}

    /**
     * Stored values for a copy of `$record`, in field order.
     *
     * @return array<string, mixed>
     */
    public function values(Record $record, Model $model, Schema $schema): array
    {
        $locales = RecordLocales::codes($record->draftLocales, $schema);
        $values = [];

        foreach ($model->fields as $field) {
            $stored = $record->draft[$field->id] ?? null;

            if (! $field->localized) {
                $value = $this->value($model, $field, '', $stored, $schema);
            } else {
                $value = [];

                foreach ($locales as $locale) {
                    $translated = $this->value($model, $field, $locale, is_array($stored) ? $stored[$locale] ?? null : null, $schema);

                    if ($translated !== null) {
                        $value[$locale] = $translated;
                    }
                }
            }

            if ($value !== null && $value !== []) {
                $values[$field->id] = $value;
            }
        }

        return $values;
    }

    /**
     * One value of the copy, in `$locale` for a translated field.
     */
    private function value(Model $model, Field $field, string $locale, mixed $value, Schema $schema): mixed
    {
        if ($value === null) {
            return null;
        }

        return $field->hasValidation('unique')
            ? $this->named($model, $field, $locale, $value)
            : $this->withOwnBlocks($field, $value, $schema);
    }

    /**
     * The first name of a copy of `$value` that no record of the model
     * holds, or null when the field cannot take one.
     */
    private function named(Model $model, Field $field, string $locale, mixed $value): mixed
    {
        $type = $this->types->find($field->type);

        if (! $type instanceof NamesCopies) {
            return null;
        }

        for ($number = 1; $number <= self::ATTEMPTS; $number++) {
            $copy = $type->copyOf($value, $number);

            // Later names only get longer, so a refused one ends the search.
            if (($type->validate($copy, $field->settings) ?? $this->types->validations()->check($copy, $field->validations)) !== null) {
                return null;
            }

            if (! $this->unique->held($model, $field, $locale, $copy)) {
                return $copy;
            }
        }

        return null;
    }

    /**
     * A stored value with new IDs for the blocks it holds and those inside
     * them.
     */
    private function withOwnBlocks(Field $field, mixed $value, Schema $schema): mixed
    {
        $type = $this->types->find($field->type);

        if (! $type instanceof ContainsBlocks) {
            return $value;
        }

        $blocks = [];

        foreach ($type->blocks($value, $field->settings) as $block) {
            foreach ($schema->model($block['type'])->fields ?? [] as $inner) {
                if (isset($block['values'][$inner->id])) {
                    $block['values'][$inner->id] = $this->withOwnBlocks($inner, $block['values'][$inner->id], $schema);
                }
            }

            $blocks[] = ['id' => Uuid::v7(), 'type' => $block['type'], 'values' => $block['values']];
        }

        return $type->withBlocks($value, $blocks, $field->settings);
    }
}
