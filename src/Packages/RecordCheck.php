<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Content\FieldValues;
use Croon\Content\Record;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * Whether this installation's applied schema accepts a record a content
 * package carries: its model must be here, every value of a field the
 * model had where the package was made must belong to a field here, and, when the package was made with another
 * schema than the one applied here, each value must be one its field's
 * type takes (a translated field holding a value per language). A
 * validation the value breaks (a length, a required value) is no
 * mismatch: the record was saved under the source's rules, and editors
 * fix it on their next save, as after a stricter validation is applied.
 */
final readonly class RecordCheck
{
    private FieldValues $values;

    public function __construct(private FieldTypes $types)
    {
        $this->values = new FieldValues($types);
    }

    /**
     * The field IDs of `$record`'s values that `$model` lacks, and whether
     * a value is one its field's type refuses (with `$values` true only).
     * Only fields its model had where the package was made (`$sourceFields`)
     * count: a record keeps the values of a field deleted since until it is
     * saved, and those mean nothing on either side.
     *
     * @param  list<string>  $sourceFields
     * @return array{missingFields: list<string>, invalid: bool}
     */
    public function problems(Record $record, Model $model, Schema $schema, bool $values, array $sourceFields): array
    {
        $missing = [];
        $invalid = false;

        foreach ([$record->draft, $record->published ?? []] as $version) {
            foreach ($version as $fieldId => $value) {
                $field = $model->field($fieldId);

                if ($field === null) {
                    if (in_array($fieldId, $sourceFields, true)) {
                        $missing[$fieldId] = $fieldId;
                    }

                    continue;
                }

                if (! $values || $invalid || $value === null) {
                    continue;
                }

                $perLocale = $field->localized ? $value : ['' => $value];

                if (! is_array($perLocale) || ($perLocale !== [] && array_is_list($perLocale))) {
                    $invalid = true;

                    continue;
                }

                foreach ($perLocale as $inLocale) {
                    $type = $this->types->find($field->type);
                    // A field whose type is missing keeps its values unchecked, as it does here.
                    $error = $type === null || $inLocale === null ? null : $type->validate($this->values->asInput($field, $inLocale, $schema), $field->settings);

                    if ($error !== null && ! in_array($error, FieldValues::INCOMPLETE, true)) {
                        $invalid = true;
                    }
                }
            }
        }

        return ['missingFields' => array_values($missing), 'invalid' => $invalid];
    }
}
