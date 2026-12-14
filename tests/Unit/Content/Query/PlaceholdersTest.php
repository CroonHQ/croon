<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Content\Query\Sort;
use Croon\Content\TitleSearch;
use Croon\Database\Connection;
use Croon\Tests\Support\TemporaryInstallation;

/**
 * Named placeholders of a statement, as PDO reads them.
 *
 * @return list<string>
 */
function placeholdersOf(string $sql): array
{
    preg_match_all('/(?<![:\w]):([A-Za-z_]\w*)/', $sql, $matches);

    return $matches[1];
}

it('sends MySQL every named placeholder once, however often a query builder repeats it', function (): void {
    $connection = (new Container(TemporaryInstallation::create(installed: true)))->connection();
    $values = $connection->table('record_values');
    $parameters = ['model' => 'm_news00000000', 'version' => 'published'];
    // Two filters on the version, as `RecordQuery` writes them, a title search,
    // and a text sort of a default order (folded, exact, and empty last).
    $where = [
        'r.model_id = :model',
        "EXISTS (SELECT 1 FROM {$values} v WHERE v.record_id = r.id AND v.version = :version AND v.field_id = :c0f)",
        "EXISTS (SELECT 1 FROM {$values} v WHERE v.record_id = r.id AND v.version = :version AND v.field_id = :c1f)",
    ];
    $parameters += ['c0f' => 'f_price0000000', 'c1f' => 'f_tags00000000'];
    [$search, $searchParameters] = (new TitleSearch(['f_title0000000'], 'école'))->condition($connection, $values);
    $where[] = 'r.' . $search;
    $parameters += $searchParameters;
    $sort = Sort::field('f_title0000000', 'ca', false, false, emptyLast: true);
    $order = $sort->orderBy($connection, 'r', 's0', $parameters);
    $sql = 'SELECT r.* FROM ' . $connection->table('records') . ' r WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . implode(', ', $order);

    [$sent, $bound] = Connection::expandRepeatedPlaceholders($sql, $parameters);
    $names = placeholdersOf($sent);

    expect(count(array_unique(placeholdersOf($sql))))->toBeLessThan(count(placeholdersOf($sql)))
        ->and($names)->toBe(array_values(array_unique($names)))
        ->and(array_diff($names, array_keys($bound)))->toBe([])
        // The statement as sent runs, every placeholder bound once.
        ->and($connection->fetchAll($sent, array_intersect_key($bound, array_flip($names))))->toBe([]);
});
