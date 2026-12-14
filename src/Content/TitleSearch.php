<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Database\Connection;
use Croon\Support\TextFold;

/**
 * A text to find in the titles of a model's records: the draft values of
 * the fields records are named after, in any language, through the value
 * index. The text matches anywhere in a value, without case or accents
 * (`ecole` finds `École`; see `Connection::folded()`), and `%`, `_`, and
 * `!` match themselves.
 */
final readonly class TitleSearch
{
    public const int MAXIMUM_LENGTH = 100;

    /**
     * @param  list<string>  $fieldIds  the fields records are named after
     */
    public function __construct(
        public array $fieldIds,
        public string $text,
    ) {}

    /**
     * A condition on `records.id`, and its parameters, for a query on
     * `$valuesTable` through `$connection`. A search without fields matches
     * nothing.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public function condition(Connection $connection, string $valuesTable): array
    {
        if ($this->fieldIds === []) {
            return ['1 = 0', []];
        }

        $parameters = [];

        foreach ($this->fieldIds as $index => $id) {
            $parameters["searchField{$index}"] = $id;
        }

        $fields = ':' . implode(', :', array_keys($parameters));
        $parameters['searchText'] = (new TextFold())->containsPattern($this->text);

        return [
            "id IN (SELECT record_id FROM {$valuesTable} WHERE version = 'draft' AND field_id IN ({$fields})"
            . ' AND ' . $connection->folded('text_value') . " LIKE :searchText ESCAPE '!')",
            $parameters,
        ];
    }
}
