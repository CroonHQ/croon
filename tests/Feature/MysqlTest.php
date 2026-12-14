<?php

declare(strict_types=1);

use Croon\Backups\BackupFailed;
use Croon\Backups\Restore\RestoredMysql;
use Croon\Backups\Restore\RestoreTables;
use Croon\Config\DatabaseConfig;
use Croon\Config\DatabaseDriver;
use Croon\Content\Record;
use Croon\Database\Connection;
use Croon\Database\Migration;
use Croon\Jobs\BatchLimits;
use Croon\Operations\OperationConflict;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Tests\Support\ContentFixture;
use Croon\Update\UpdateStore;

/*
 * What only a MySQL server shows: its transactions read the database as it
 * was when they began, and its tables may share a database with other
 * applications'. These tests run when `CROON_TEST_MYSQL` names a database
 * to use and throw away (see the README); each has a table prefix of its own.
 */

/**
 * The database `CROON_TEST_MYSQL` names, as `mysql://user:password@host:port/name`,
 * with a new prefix; null when it names none.
 */
function mysqlDatabase(): ?DatabaseConfig
{
    $url = parse_url((string) getenv('CROON_TEST_MYSQL'));

    if (! is_array($url) || ! isset($url['host'], $url['path'])) {
        return null;
    }

    return new DatabaseConfig(
        DatabaseDriver::Mysql,
        't' . bin2hex(random_bytes(4)) . '_',
        host: $url['host'],
        port: $url['port'] ?? 3306,
        name: ltrim($url['path'], '/'),
        user: rawurldecode($url['user'] ?? ''),
        password: rawurldecode($url['pass'] ?? ''),
    );
}

/** An installation on MySQL, with the content structure of the fixture. */
function mysqlInstallation(): ContentFixture
{
    return ContentFixture::create(mysqlDatabase() ?? throw new LogicException('CROON_TEST_MYSQL names no database.'));
}

/**
 * The tables of the test's database whose name starts with `$start`.
 *
 * @return list<string>
 */
function mysqlTables(Connection $connection, string $start): array
{
    $names = array_map(static fn(array $row): mixed => array_values($row)[0] ?? null, $connection->fetchAll('SHOW TABLES'));

    return array_values(array_filter($names, static fn(mixed $name): bool => is_string($name) && str_starts_with($name, $start)));
}

/**
 * Runs `$name`, which starts a job, and the job until it ends.
 *
 * @param  array<string, mixed>  $input
 * @return array<mixed> the job
 */
function mysqlJob(ContentFixture $content, string $name, array $input): array
{
    $response = operation($content->paths, $content->session, $name, $input);
    $job = (array) json($response, 'job');

    for ($batch = 0; $batch < 200 && ($job['state'] ?? null) === 'converting' && ($job['error'] ?? null) === null; $batch++) {
        $response = operation($content->paths, $content->session, 'backups.run', ['id' => $job['id'] ?? '']);
        $job = (array) json($response, 'job');
    }

    return ($job['state'] ?? null) === 'done' ? $job : throw new LogicException("{$name} did not end: " . $response->getContent());
}

/**
 * The restore of a dump that makes `$tables`, each with one row, and then
 * runs `$end`.
 *
 * @param  list<string>  $tables  without the prefix
 * @param  list<Migration>  $migrations  this version's
 */
function mysqlRestore(ContentFixture $content, array $tables, string $end = '', array $migrations = []): RestoredMysql
{
    $container = testContainer($content->paths);
    $config = $container->config()->database;
    $dump = '';

    foreach ($tables as $table) {
        $name = "`{$config->prefix}{$table}`";
        $row = $table === 'migrations' ? "'acme.1'" : "'kept'";
        $dump .= "DROP TABLE IF EXISTS {$name};\nCREATE TABLE {$name} (`id` varchar(190) NOT NULL PRIMARY KEY);\nINSERT INTO {$name} (`id`) VALUES\n({$row});\n";
    }

    $file = $content->paths->storage('dump.sql');
    file_put_contents($file, $dump . $end);

    return new RestoredMysql($config, $content->paths->root, $file, $migrations, $content->paths->storage('migrate.lock'), new RestoreTables(new UpdateStore($content->paths->storage('restore'))));
}

it('on MySQL, refuses to publish or unpublish a draft someone else saved since the transaction read it', function (string $action): void {
    $content = mysqlInstallation();
    $price = $content->fields['price'];
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'price' => 1], publish: $action === 'unpublish');
    $mine = testContainer($content->paths);
    $theirs = testContainer($content->paths);
    $schema = $mine->schemaFiles()->load();
    $model = $schema->model($content->newsModel) ?? throw new LogicException('No model.');
    $index = static fn(): array => $theirs->connection()->fetchAll('SELECT * FROM ' . $theirs->connection()->table('record_values') . ' WHERE record_id = :id ORDER BY version, field_id, locale', ['id' => $id]);
    $saved = [];

    $attempt = static function () use ($mine, $theirs, $id, $model, $schema, $action, $index, $price, &$saved): void {
        $mine->connection()->transaction(static function () use ($mine, $theirs, $id, $model, $schema, $action, $index, $price, &$saved): void {
            $read = $mine->records()->find($id) ?? throw new LogicException('No record.');
            $theirs->records()->saveDraft($read, $model, $schema, [...$read->draft, $price => 2], null, 'other');
            $saved = $index();

            $action === 'publish'
                ? $mine->records()->publish($read, $model, $schema, 'test')
                : $mine->records()->unpublish($read, $model, $schema, 'test');
        });
    };

    expect($attempt)->toThrow(OperationConflict::class);

    $stored = $theirs->records()->find($id);

    expect($stored?->draft[$price] ?? null)->toBe(2)
        ->and($stored?->published[$price] ?? null)->toBe($action === 'unpublish' ? 1 : null)
        ->and($index())->toBe($saved);
})->with(['publish', 'unpublish'])->skip(fn(): bool => mysqlDatabase() === null, 'CROON_TEST_MYSQL names no database');

it('on MySQL, publishes again what is already published as it is', function (): void {
    $content = mysqlInstallation();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $container = testContainer($content->paths);
    $schema = $container->schemaFiles()->load();
    $model = $schema->model($content->newsModel) ?? throw new LogicException('No model.');
    $read = $container->records()->find($id) ?? throw new LogicException('No record.');
    // The row MySQL is asked to write is the one it has, so it counts no row written.
    $again = static fn(Model $model, Schema $schema): Record => $container->records()->publish($read, $model, $schema, 'test');
    $again($model, $schema);

    expect($again($model, $schema)->published)->toBe($read->draft);
})->skip(fn(): bool => mysqlDatabase() === null, 'CROON_TEST_MYSQL names no database');

it('on MySQL, counts the records that link to samples', function (): void {
    $content = mysqlInstallation();
    $sample = jsonText(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Travel'], 'sample' => true]), 'record.id');
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'category' => $sample], publish: false);

    expect(json(operation($content->paths, $content->session, 'samples.list'), 'linked'))->toBe(1);
})->skip(fn(): bool => mysqlDatabase() === null, 'CROON_TEST_MYSQL names no database');

it('on MySQL, restores a backup without touching tables that are not its own, whatever their name', function (): void {
    $content = mysqlInstallation();
    $paths = $content->paths;
    $connection = testContainer($paths)->connection();
    $content->record($content->categoryModel, ['name' => 'Travel']);
    $backup = mysqlJob($content, 'backups.create', ['media' => false]);
    $report = (array) ($backup['report'] ?? []);
    $content->record($content->categoryModel, ['name' => 'Food']);
    $foreign = array_map($connection->table(...), ['_replaced_items', '_restoring_items', 'items', 'replaced_records', 'restoring_records']);

    foreach ($foreign as $table) {
        $connection->execute("CREATE TABLE {$table} (id INT PRIMARY KEY)");
        $connection->execute("INSERT INTO {$table} (id) VALUES (7)");
    }

    mysqlJob($content, 'backups.restore', ['file' => $report['file'] ?? '']);
    $names = array_column((array) json(request('GET', '/api/content/category', $paths->root), 'data'), 'name');
    $kept = array_map(static fn(string $table): mixed => $connection->fetchValue("SELECT id FROM {$table}"), $foreign);

    expect($names)->toBe(['Travel'])
        ->and($kept)->toBe([7, 7, 7, 7, 7])
        ->and(mysqlTables($connection, trim($connection->table('_re'), '`')))->toBe([trim($foreign[0], '`'), trim($foreign[1], '`')]);
})->skip(fn(): bool => mysqlDatabase() === null, 'CROON_TEST_MYSQL names no database');

it('on MySQL, removes what a restore that stopped halfway made, also of a package not installed here', function (): void {
    $content = mysqlInstallation();
    $connection = testContainer($content->paths)->connection();
    $start = trim($connection->table('_re'), '`');
    // `acme_old` is loaded before `migrations`, which would tell that Acme has tables.
    $stopped = mysqlRestore($content, ['acme_old', 'jobs'], "DELETE FROM `users`;\n");

    expect(static fn(): ?int => $stopped->prepare(0, new BatchLimits()))->toThrow(BackupFailed::class)
        ->and(mysqlTables($connection, $start))->toHaveCount(2);

    // The next restore starts without them, and none of them comes into use with it.
    $next = mysqlRestore($content, ['acme_votes', 'jobs', 'migrations']);
    $position = 0;

    do {
        // One statement at a time, each batch in a request of its own.
        $position = $next->prepare($position, new BatchLimits(records: 1));
    } while ($position !== null);

    $next->replace();
    $next->clean();

    expect(mysqlTables($connection, $start))->toBe([])
        ->and(mysqlTables($connection, trim($connection->table('acme_'), '`')))->toBe([trim($connection->table('acme_votes'), '`')])
        ->and($connection->fetchValue('SELECT id FROM ' . $connection->table('acme_votes')))->toBe('kept');
})->skip(fn(): bool => mysqlDatabase() === null, 'CROON_TEST_MYSQL names no database');

it('on MySQL, stops a restore at a table another application has under a name it needs', function (string $taken): void {
    $content = mysqlInstallation();
    $connection = testContainer($content->paths)->connection();
    $foreign = $connection->table($taken);
    $connection->execute("CREATE TABLE {$foreign} (id INT PRIMARY KEY)");
    $connection->execute("INSERT INTO {$foreign} (id) VALUES (7)");
    $restore = mysqlRestore($content, ['acme_votes', 'jobs', 'migrations']);

    expect(static function () use ($restore): void {
        $restore->prepare(0, new BatchLimits());
        $restore->replace();
    })->toThrow(BackupFailed::class, 'is not Croon\'s');

    $restore->clean();

    expect($connection->fetchValue("SELECT id FROM {$foreign}"))->toBe(7)
        ->and(mysqlTables($connection, trim($connection->table('_re'), '`')))->toBe(str_starts_with($taken, '_') ? [trim($foreign, '`')] : []);
})->with(['_restoring_jobs', '_replaced_records', 'acme_votes'])->skip(fn(): bool => mysqlDatabase() === null, 'CROON_TEST_MYSQL names no database');

it('on MySQL, puts everything back when this version’s tables cannot be made in the backup’s', function (): void {
    $content = mysqlInstallation();
    $id = $content->record($content->categoryModel, ['name' => 'Travel']);
    $connection = testContainer($content->paths)->connection();
    $before = mysqlTables($connection, trim($connection->table(''), '`'));
    // Another application's: the backup knows a package named Acme, and this installation does not.
    $foreign = $connection->table('acme_orders');
    $connection->execute("CREATE TABLE {$foreign} (id INT PRIMARY KEY)");
    $work = $content->paths->storage('restore');
    $restore = mysqlRestore($content, ['acme_votes', 'jobs', 'migrations'], migrations: [new class ($work) implements Migration {
        public function __construct(private readonly string $work) {}

        public function id(): string
        {
            return '2099_01_01_000001_fails_halfway';
        }

        public function up(Connection $connection): void
        {
            $connection->execute('CREATE TABLE ' . $connection->table('acme_later') . ' (id INT PRIMARY KEY)');

            // From here nothing can be written down, as on a full disk.
            chmod($this->work, 0555);

            throw new RuntimeException('Halfway.');
        }
    }]);
    $restore->prepare(0, new BatchLimits(seconds: 60));
    $taken = $connection->table('_restoring_acme_later');
    $connection->execute("CREATE TABLE {$taken} (id INT PRIMARY KEY)");

    // Again gives the same: the first try left no table that stops it.
    expect($restore->replace(...))->toThrow(RuntimeException::class, 'Halfway.')
        ->and(chmod($work, 0775))->toBeTrue()
        ->and($restore->replace(...))->toThrow(RuntimeException::class, 'Halfway.');

    chmod($work, 0775);
    $restore->clean();
    $tables = [...$before, trim($foreign, '`'), trim($taken, '`')];
    sort($tables, SORT_STRING);

    expect(mysqlTables($connection, trim($connection->table(''), '`')))->toEqualCanonicalizing($tables)
        ->and(testContainer($content->paths)->records()->find($id))->not->toBeNull();
})->skip(fn(): bool => mysqlDatabase() === null, 'CROON_TEST_MYSQL names no database');

it('on MySQL, loads the backup again before it retries an exchange that was undone', function (): void {
    $content = mysqlInstallation();
    $paths = $content->paths;
    $content->record($content->categoryModel, ['name' => 'Travel']);
    $backup = mysqlJob($content, 'backups.create', ['media' => false]);
    $report = (array) ($backup['report'] ?? []);
    $job = (array) json(operation($paths, $content->session, 'backups.restore', ['file' => $report['file'] ?? '']), 'job');
    $run = static function () use ($paths, $content, &$job): void {
        $job = (array) json(operation($paths, $content->session, 'backups.run', ['id' => $job['id'] ?? '']), 'job');
    };

    for ($batch = 0; $batch < 200 && ((array) ($job['report'] ?? []))['stage'] !== 'swap'; $batch++) {
        $run();
    }

    chmod($paths->schema(), 0o555);
    $run();
    chmod($paths->schema(), 0o755);

    expect($job['error'] ?? null)->toBe('write_failed');

    // As migrations that got only halfway leave the backup's tables.
    $connection = testContainer($paths)->connection();
    $connection->execute('DELETE FROM ' . $connection->table('_restoring_records'));

    for ($batch = 0; $batch < 200 && ($batch === 0 || ($job['error'] ?? null) === null) && ($job['state'] ?? null) === 'converting'; $batch++) {
        $run();
    }

    expect($job['state'] ?? null)->toBe('done')
        ->and(array_column((array) json(request('GET', '/api/content/category', $paths->root), 'data'), 'name'))->toBe(['Travel']);
})->skip(fn(): bool => mysqlDatabase() === null, 'CROON_TEST_MYSQL names no database');
