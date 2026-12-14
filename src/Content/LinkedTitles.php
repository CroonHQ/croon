<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Auth\ContentScope;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\ReferencesRecords;
use Croon\Schema\Schema;

/**
 * Names the records that the relation fields of a page of records link to,
 * as the panel's relation chips name them: the draft title of each linked
 * record, in the primary language (or the record's first one when it is not
 * written in it). Every linked record of the page is read together, in one
 * query, so a list never asks once per row.
 */
final readonly class LinkedTitles
{
    public function __construct(
        private RecordRepository $records,
        private FieldTypes $types,
    ) {}

    /**
     * The title of each linked record, by record ID: a string (empty when
     * the record has no title), or null when its model is outside what
     * `$scope` reads, so its title is never revealed. Links to records that
     * no longer exist are left out.
     *
     * @param  list<Record>  $records  the page of records
     * @param  list<Field>  $fields  relation fields of their model
     * @return array<string, string|null>
     */
    public function of(array $records, array $fields, Schema $schema, ContentScope $scope): array
    {
        $ids = [];

        foreach ($records as $record) {
            foreach ($fields as $field) {
                array_push($ids, ...$this->linked($record, $field, $schema));
            }
        }

        $titles = [];

        foreach ($this->records->findMany(array_values(array_unique($ids))) as $id => $linked) {
            $model = $schema->model($linked->modelId);

            if ($model === null) {
                continue;
            }

            $titles[$id] = $scope->reads($model->id) ? RecordTitle::of($linked, $model, $schema) : null;
        }

        return $titles;
    }

    /**
     * The IDs a record's draft links to through `$field`, in the language
     * the record is listed in.
     *
     * @return list<string>
     */
    private function linked(Record $record, Field $field, Schema $schema): array
    {
        $type = $this->types->find($field->type);
        $value = $record->draft[$field->id] ?? null;

        if (! $type instanceof ReferencesRecords) {
            return [];
        }

        if ($field->localized) {
            $value = is_array($value) ? $value[RecordTitle::locale($record, $schema)] ?? null : null;
        }

        return $value === null ? [] : $type->recordIds($value, $field->settings);
    }
}
