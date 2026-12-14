<?php

declare(strict_types=1);

use Croon\Backups\BackupFailed;
use Croon\Backups\Restore\SqlDumpReader;
use Croon\Backups\SqlDumpWriter;

/**
 * Reads `$dump` two statements at a time, as batches do.
 *
 * @return list<string> the statements to run
 */
function readDump(string $dump): array
{
    $file = (string) tempnam(sys_get_temp_dir(), 'croon-dump');
    file_put_contents($file, $dump);
    $reader = new SqlDumpReader($file, 'croon_', 'croon_restoring_');
    $statements = [];
    $position = 0;

    try {
        do {
            $batch = 0;
            $position = $reader->read($position, static function (string $statement) use (&$statements, &$batch): bool {
                $statements[] = $statement;

                return ++$batch < 2;
            });
        } while ($position !== null);
    } finally {
        unlink($file);
    }

    return $statements;
}

it('gives the statements of a dump on tables of their own, across batches', function (): void {
    $writer = new SqlDumpWriter();
    $create = "CREATE TABLE `croon_records` (\n  `id` char(36) NOT NULL DEFAULT 'a;',\n  PRIMARY KEY (`id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='SELECT \"it\\'s\"'";
    $rows = [['id' => "a';\nDROP TABLE `users`; -- \\", 'n' => 1.5], ['id' => 'é "`', 'n' => null], ['id' => '', 'n' => -3]];
    $dump = $writer->header('1.0.0', '2026-01-01T00:00:00Z', 'croon_') . $writer->table('croon_records', $create) . $writer->insert('croon_records', $rows) . $writer->table('croon_jobs', 'CREATE TABLE `croon_jobs` (`id` int)') . $writer->footer();

    expect(readDump($dump))->toBe([
        'DROP TABLE IF EXISTS `croon_restoring_records`',
        str_replace('`croon_records`', '`croon_restoring_records`', $create),
        'REPLACE INTO `croon_restoring_records` (`id`, `n`) VALUES' . "\n"
            . "('a\\';\\nDROP TABLE `users`; -- \\\\', 1.5),\n('é \"`', NULL),\n('', -3)",
        'DROP TABLE IF EXISTS `croon_restoring_jobs`',
        'CREATE TABLE `croon_restoring_jobs` (`id` int)',
    ]);
});

it('takes the definition of an encrypted table', function (): void {
    expect(readDump("CREATE TABLE `croon_a` (`id` int) ENGINE=InnoDB /*!80016 ENCRYPTION='Y' */;\n"))->toHaveCount(1);
});

it('refuses anything Croon does not write in a dump', function (string $statement): void {
    expect(static fn(): array => readDump($statement . "\n"))->toThrow(BackupFailed::class);
})->with([
    'another table' => 'DROP TABLE IF EXISTS `wp_users`;',
    'another database' => 'DROP TABLE IF EXISTS `croon_a`, `other`.`croon_b`;',
    'another statement' => 'DELETE FROM `croon_records`;',
    'two statements' => 'DROP TABLE IF EXISTS `croon_a`; DROP DATABASE other;',
    'a setting' => 'SET GLOBAL general_log = 1;',
    'a table from a query' => 'CREATE TABLE `croon_a` (`id` int) SELECT * FROM wp_users;',
    'a query behind a quote in double quotes' => 'CREATE TABLE `croon_a` (`id` int) COMMENT "\'" SELECT 1 AS "\'";',
    'a query behind a quote in a comment' => "CREATE TABLE `croon_a` (`id` int) /* ' */ SELECT 1 AS /* ' */ a;",
    'a table elsewhere' => "CREATE TABLE `croon_a` (`id` int) DATA DIRECTORY='/tmp';",
    'another engine' => 'CREATE TABLE `croon_a` (`id` int) ENGINE=FEDERATED;',
    'a value from a function' => "INSERT INTO `croon_a` (`id`) VALUES\n(LOAD_FILE('/etc/passwd'));",
    'a value from a query' => "INSERT INTO `croon_a` (`id`) VALUES\n((SELECT 1));",
    'rows on a condition' => "INSERT INTO `croon_a` (`id`) VALUES\n(1) ON DUPLICATE KEY UPDATE id = 2;",
    'an end halfway' => "INSERT INTO `croon_a` (`id`) VALUES\n(1),",
]);
