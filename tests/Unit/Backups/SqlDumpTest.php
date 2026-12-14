<?php

declare(strict_types=1);

use Croon\Backups\BackupFailed;
use Croon\Backups\DumpPosition;
use Croon\Backups\DumpSource;
use Croon\Backups\MysqlDump;
use Croon\Backups\SqlDumpWriter;
use Croon\Jobs\BatchLimits;
use Croon\Tests\Support\TemporaryInstallation;

/**
 * Tables in memory, keyed by their integer primary key `id`, read as
 * `MysqlTables` reads MySQL. Tests change them between batches.
 */
final class MemorySource implements DumpSource
{
    /**
     * @param  array<string, array<int, array<string, mixed>>>  $tables
     */
    public function __construct(public array $tables) {}

    public function tables(): array
    {
        return array_keys($this->tables);
    }

    public function createStatement(string $table): string
    {
        return "CREATE TABLE `{$table}` (`id` int NOT NULL, PRIMARY KEY (`id`))";
    }

    public function primaryKey(string $table): array
    {
        return ['id'];
    }

    public function rows(string $table, ?array $after, int $limit): array
    {
        $rows = $this->tables[$table];
        ksort($rows);
        $from = is_int($after[0] ?? null) ? $after[0] : PHP_INT_MIN;

        return array_slice(array_values(array_filter($rows, static fn(int $id): bool => $id > $from, ARRAY_FILTER_USE_KEY)), 0, $limit);
    }
}

it('writes values as MySQL literals that survive any text', function (): void {
    expect(SqlDumpWriter::literal(null))->toBe('NULL')
        ->and(SqlDumpWriter::literal(42))->toBe('42')
        ->and(SqlDumpWriter::literal(1.5))->toBe('1.5')
        ->and(SqlDumpWriter::literal(true))->toBe('1')
        ->and(SqlDumpWriter::literal("It's a \\ path\n\r\0\x1A"))->toBe("'It\\'s a \\\\ path\\n\\r\\0\\Z'")
        ->and(SqlDumpWriter::literal('{"title":"Café"}'))->toBe('\'{"title":"Café"}\'')
        ->and(SqlDumpWriter::identifier('odd`name'))->toBe('`odd``name`');
});

it('writes a table and its rows as one multi-row INSERT', function (): void {
    $writer = new SqlDumpWriter();

    expect($writer->table('croon_users', 'CREATE TABLE `croon_users` (`id` char(36))'))
        ->toBe("\nDROP TABLE IF EXISTS `croon_users`;\nCREATE TABLE `croon_users` (`id` char(36));\n")
        ->and($writer->insert('croon_users', [['id' => 'a', 'name' => null], ['id' => 'b', 'name' => 'Ada']]))
        ->toBe("INSERT INTO `croon_users` (`id`, `name`) VALUES\n('a', NULL),\n('b', 'Ada');\n")
        ->and($writer->insert('croon_users', []))->toBe('')
        ->and($writer->header('1.0.0', '2026-11-16 12:00:00 UTC', 'croon_'))->toContain("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n");
});

it('dumps tables page by page across batches, resuming where the last saved one ended', function (): void {
    $file = TemporaryInstallation::create()->storage('dump.sql');
    $rows = [];

    foreach (range(1, MysqlDump::PAGE + 20) as $id) {
        $rows[$id] = ['id' => $id, 'title' => "Row {$id}"];
    }

    $dump = new MysqlDump(new MemorySource(['croon_records' => $rows, 'croon_users' => [1 => ['id' => 1, 'title' => 'Ada']]]));

    // One page per batch: the first item of a batch is always allowed.
    $first = $dump->write($file, new DumpPosition(), new BatchLimits(records: 1), "-- header\n");
    expect($first->toArray())->toMatchArray(['table' => 0, 'after' => [MysqlDump::PAGE], 'done' => false]);

    // A batch that wrote and never saved is cut off by the next one.
    file_put_contents($file, 'INSERT INTO lost;', FILE_APPEND);
    $second = $dump->write($file, $first, new BatchLimits(records: 1), "-- header\n");
    $last = $dump->write($file, $second, new BatchLimits(), "-- header\n");
    $sql = (string) file_get_contents($file);

    expect($second->toArray())->toMatchArray(['table' => 1, 'after' => null, 'done' => false])
        ->and($last->done)->toBeTrue()
        ->and($last->bytes)->toBe(strlen($sql))
        ->and(substr_count($sql, '-- header'))->toBe(1)
        ->and($sql)->not->toContain('lost')
        ->and(substr_count($sql, 'DROP TABLE IF EXISTS'))->toBe(2)
        ->and(substr_count($sql, 'INSERT INTO `croon_records`'))->toBe(2)
        ->and(substr_count($sql, ", 'Row "))->toBe(MysqlDump::PAGE + 20)
        ->and($sql)->toEndWith("SET FOREIGN_KEY_CHECKS = 1;\n");
});

it('writes each row once when rows are saved or deleted between batches', function (): void {
    $file = TemporaryInstallation::create()->storage('dump.sql');
    $rows = [];

    foreach (range(10, (MysqlDump::PAGE + 50) * 10, 10) as $id) {
        $rows[$id] = ['id' => $id, 'title' => "Row {$id}"];
    }

    $source = new MemorySource(['croon_records' => $rows]);
    $dump = new MysqlDump($source);
    $first = $dump->write($file, new DumpPosition(), new BatchLimits(records: 1), '');

    // Between batches: a row before the cursor and one after it are added,
    // and rows on both sides are deleted.
    $source->tables['croon_records'][5] = ['id' => 5, 'title' => 'Row 5'];
    $source->tables['croon_records'][5_005] = ['id' => 5_005, 'title' => 'Row 5005'];
    unset($source->tables['croon_records'][20], $source->tables['croon_records'][5_010]);
    $dump->write($file, $first, new BatchLimits(), '');
    preg_match_all("/\\((\\d+), 'Row/", (string) file_get_contents($file), $matches);
    $written = array_map(intval(...), $matches[1]);
    $expected = array_values(array_diff(array_keys($rows), [5_010]));
    $expected[] = 5_005;
    sort($expected);

    expect($written)->toBe(array_values(array_unique($written)))
        ->and($written)->toBe($expected);
});

it('fails when tables are added between batches, which it would hold only in part', function (): void {
    $file = TemporaryInstallation::create()->storage('dump.sql');
    $source = new MemorySource(['croon_records' => [1 => ['id' => 1, 'title' => 'Row']], 'croon_users' => [1 => ['id' => 1, 'title' => 'Ada']]]);
    $dump = new MysqlDump($source);
    $first = $dump->write($file, new DumpPosition(), new BatchLimits(records: 1), "-- header\n");
    $source->tables = ['croon_acme_ratings' => [], ...$source->tables];

    expect(fn() => $dump->write($file, DumpPosition::fromArray($first->toArray()), new BatchLimits(), ''))->toThrow(BackupFailed::class);
});

it('splits a page into INSERTs of at most a megabyte', function (): void {
    $big = str_repeat('x', 400_000);
    $rows = array_map(static fn(int $id): array => ['id' => $id, 'body' => $big], range(1, 5));
    $sql = (new SqlDumpWriter())->insert('croon_records', $rows);

    expect(substr_count($sql, 'INSERT INTO'))->toBe(3);

    foreach (explode('INSERT INTO', $sql) as $statement) {
        expect(strlen($statement))->toBeLessThan(SqlDumpWriter::INSERT_BYTES + 200);
    }
});
