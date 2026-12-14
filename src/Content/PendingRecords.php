<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Database\Connection;

/**
 * Records with changes waiting to go on the site: drafts never published,
 * records taken off the site and edited since, and published records whose
 * draft differs from the published version, in values or in languages.
 * Every write stores it with the record (`pending`), so they are listed
 * and counted from one indexed column, without reading values.
 */
final readonly class PendingRecords
{
    private const string PENDING = 'pending = 1';

    public function __construct(private Connection $connection) {}

    /**
     * How many records of each of these models are pending, leaving out
     * models with none, in one query.
     *
     * @param  list<string>  $modelIds
     * @return array<string, int> by model ID
     */
    public function counts(array $modelIds): array
    {
        if ($modelIds === []) {
            return [];
        }

        [$in, $parameters] = self::in($modelIds);
        $counts = [];

        foreach ($this->connection->fetchAll(
            'SELECT model_id, COUNT(*) AS pending FROM ' . $this->connection->table('records')
            . " WHERE model_id IN ({$in}) AND " . self::PENDING . ' GROUP BY model_id',
            $parameters,
        ) as $row) {
            if (is_string($row['model_id'] ?? null) && is_numeric($row['pending'] ?? null)) {
                $counts[$row['model_id']] = (int) $row['pending'];
            }
        }

        return $counts;
    }

    /**
     * A page of the pending records of these models, most recently changed
     * first.
     *
     * @param  list<string>  $modelIds
     * @return list<Record>
     */
    public function page(array $modelIds, int $limit, int $offset): array
    {
        if ($modelIds === [] || $limit < 1) {
            return [];
        }

        [$in, $parameters] = self::in($modelIds);

        return array_map(Record::fromRow(...), $this->connection->fetchAll(
            'SELECT * FROM ' . $this->connection->table('records')
            . " WHERE model_id IN ({$in}) AND " . self::PENDING
            . ' ORDER BY updated_at DESC, id DESC LIMIT ' . $limit . ' OFFSET ' . max(0, $offset),
            $parameters,
        ));
    }

    /**
     * Placeholders and parameters for `IN (…)`.
     *
     * @param  list<string>  $values
     * @return array{0: string, 1: array<string, string>}
     */
    private static function in(array $values): array
    {
        $parameters = [];

        foreach ($values as $index => $value) {
            $parameters["model{$index}"] = $value;
        }

        return [':' . implode(', :', array_keys($parameters)), $parameters];
    }
}
