<?php

declare(strict_types=1);

namespace Croon\Content\Query;

use Croon\Content\Record;
use Croon\Content\Version;
use Croon\Database\Connection;

/**
 * Finds records of a model through the value index: filters become EXISTS
 * subqueries and sort keys correlated subqueries, which SQLite and MySQL run
 * the same way. Ties are broken by ID, newest first, so pages are stable.
 * A record's languages are matched in its own row (a JSON list of quoted
 * codes, matched with LIKE), so restricting a query to one language adds
 * no join.
 */
final readonly class RecordQuery
{
    public function __construct(private Connection $connection) {}

    /**
     * @param  list<Condition>  $conditions
     * @param  list<Sort>  $sorts
     * @param  list<string>|null  $ids  restrict to these record IDs
     * @param  AvailableIn|null  $availableIn  restrict to records available in a language
     * @return array{records: list<Record>, total: int}
     */
    public function run(
        string $modelId,
        Version $version,
        array $conditions,
        array $sorts,
        int $limit,
        int $offset,
        ?array $ids = null,
        ?AvailableIn $availableIn = null,
    ): array {
        $parameters = ['model' => $modelId];
        $where = ['r.model_id = :model'];

        if ($version === Version::Published) {
            $where[] = 'r.published IS NOT NULL';
        }

        if ($ids !== null) {
            $where[] = $ids === [] ? '1 = 0' : 'r.id IN (' . $this->placeholders('id', $ids, $parameters) . ')';
        }

        if ($availableIn !== null) {
            $where[] = $this->availability($availableIn, $version === Version::Draft ? 'r.draft_locales' : 'r.published_locales', $parameters);
        }

        foreach ($conditions as $index => $condition) {
            $parameters['version'] = $version->value;
            $where[] = $condition->where($this->connection, 'r', "c{$index}", $parameters);
        }

        $from = ' FROM ' . $this->connection->table('records') . ' r WHERE ' . implode(' AND ', $where);
        $total = $this->connection->fetchValue('SELECT COUNT(*)' . $from, $parameters);
        $order = [];

        // Sort subqueries add parameters the count above must not receive.
        foreach ($sorts as $index => $sort) {
            if ($sort->fieldId !== null) {
                $parameters['version'] = $version->value;
            }

            $order = [...$order, ...$sort->orderBy($this->connection, 'r', "s{$index}", $parameters, $version)];
        }

        $order[] = 'r.id DESC';
        $rows = $this->connection->fetchAll(
            'SELECT r.*' . $from . ' ORDER BY ' . implode(', ', $order)
            . ' LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $parameters,
        );

        return [
            'records' => array_map(Record::fromRow(...), $rows),
            'total' => is_numeric($total) ? (int) $total : 0,
        ];
    }

    /**
     * @param  array<string, scalar|null>  $parameters
     */
    private function availability(AvailableIn $availableIn, string $column, array &$parameters): string
    {
        $parameters['inLocale'] = '%"' . $availableIn->code . '"%';
        $none = [];

        foreach ($availableIn->projectCodes as $index => $code) {
            $parameters["projectLocale{$index}"] = '%"' . $code . '"%';
            $none[] = "{$column} NOT LIKE :projectLocale{$index}";
        }

        return "({$column} IS NULL OR {$column} LIKE :inLocale OR (" . implode(' AND ', $none) . '))';
    }

    /**
     * @param  list<scalar|null>  $values
     * @param  array<string, scalar|null>  $parameters
     */
    private function placeholders(string $key, array $values, array &$parameters): string
    {
        $names = [];

        foreach ($values as $index => $value) {
            $parameters["{$key}_{$index}"] = $value;
            $names[] = ":{$key}_{$index}";
        }

        return implode(', ', $names);
    }
}
