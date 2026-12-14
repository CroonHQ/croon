<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\Model;
use JsonSerializable;

/**
 * A checked conversion of one field: the field before and after, the model
 * after (title and references adjusted), what the schema loses on the way
 * (`adjustments`), and how each stored value is rewritten: by a converter
 * when the type changes, and into the other shape when translation is
 * turned on or off (`translation`).
 */
final readonly class ConversionPlan implements JsonSerializable
{
    /**
     * @param  array{validations: list<string>, editor: array{from: string, to: string}|null, default: string|null, titleField: bool, references: list<array{field: string, setting: string}>}  $adjustments
     */
    public function __construct(
        public Model $model,
        public Field $from,
        public Field $to,
        public array $adjustments,
        private ?Converter $converter,
        private FieldType $type,
        public ?TranslationChange $translation = null,
    ) {}

    /**
     * One value converted and checked against the target type: a value the
     * type refuses, or one cleaning leaves empty, is cleared.
     */
    public function convertValue(mixed $value, RecordModels $records): ConvertedValue
    {
        // The type stays: values are already stored as it keeps them.
        if ($this->converter === null) {
            return ConvertedValue::kept($value);
        }

        $converted = $this->converter->convert($value, $this->from, $this->to, $records);

        if ($converted->value === null || $this->type->validate($converted->value, $this->to->settings) !== null) {
            return ConvertedValue::cleared();
        }

        $normalized = $this->type->normalizeValue($converted->value, $this->to->settings);

        return match (true) {
            $normalized === null => ConvertedValue::cleared(),
            $converted->outcome === ValueOutcome::Kept => ConvertedValue::kept($normalized),
            default => ConvertedValue::changed($normalized),
        };
    }

    /**
     * The stored value of the field in one version of a record, written in
     * `$recordLocales`, converted language by language for a translated
     * field, or moved into its new shape when translation is turned on or
     * off.
     *
     * @param  non-empty-list<string>  $recordLocales
     */
    public function convertStored(mixed $stored, RecordModels $records, array $recordLocales): ConvertedField
    {
        // Turning translation on or off keeps the type: values only change shape.
        if ($this->translation !== null) {
            return $this->translation->reshape($stored, $recordLocales);
        }

        if ($stored === null) {
            return new ConvertedField(null, null, []);
        }

        $perLocale = $this->from->localized && is_array($stored) ? $stored : ['' => $stored];
        $outcome = null;
        $values = [];

        foreach ($perLocale as $locale => $value) {
            if ($value === null) {
                continue;
            }

            $converted = $this->convertValue($value, $records);
            $outcome = $outcome === null ? $converted->outcome : $outcome->worst($converted->outcome);

            if ($converted->value !== null) {
                $values[(string) $locale] = $converted->value;
            }
        }

        $result = $this->from->localized ? ($values === [] ? null : $values) : ($values[''] ?? null);

        return new ConvertedField($result, $outcome, $values);
    }

    /**
     * @return array{field: Field, adjustments: array<string, mixed>}
     */
    public function jsonSerialize(): array
    {
        return ['field' => $this->to, 'adjustments' => $this->adjustments];
    }
}
