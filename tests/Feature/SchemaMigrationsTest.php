<?php

declare(strict_types=1);

use Croon\Paths;
use Croon\Schema\CanonicalJson;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs a job with `jobs.run` until it stops running or reports an error.
 */
function migrationRun(Paths $paths, string $credentials, string $id): Response
{
    for ($run = 0; $run < 50; $run++) {
        $response = operation($paths, $credentials, 'jobs.run', ['id' => $id]);

        if (! in_array(json($response, 'job.state'), ['checking', 'converting'], true) || json($response, 'job.error') !== null) {
            return $response;
        }
    }

    throw new LogicException('The job did not stop running.');
}

/**
 * Converts a field (or turns its translation on or off) through the panel's
 * operations, to the end, and returns the last answer of `jobs.run`.
 *
 * @param  array<string, mixed>  $change  `type` and `settings`, or `localized` with its options
 */
function migrationConvert(ContentFixture $content, string $modelId, string $fieldId, array $change): Response
{
    $started = operation($content->paths, $content->session, 'fields.convert', ['modelId' => $modelId, 'id' => $fieldId] + $change);
    $id = jsonText($started, 'job.id');
    migrationRun($content->paths, $content->session, $id);
    operation($content->paths, $content->session, 'jobs.confirm', ['id' => $id]);

    return migrationRun($content->paths, $content->session, $id);
}

/**
 * The migration files of an installation, decoded, by file name.
 *
 * @return array<string, array<mixed>>
 */
function migrationFiles(Paths $paths): array
{
    $files = [];

    foreach (glob($paths->schema('migrations/*.json')) ?: [] as $path) {
        $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        $files[basename($path)] = is_array($data) ? $data : [];
    }

    return $files;
}

/**
 * The value at a dot path of decoded data, such as `steps.0.from`, or null.
 */
function migrationAt(mixed $data, string $path): mixed
{
    foreach (explode('.', $path) as $segment) {
        if (! is_array($data) || ! array_key_exists($segment, $data)) {
            return null;
        }

        $data = $data[$segment];
    }

    return $data;
}

/**
 * The text at a dot path of decoded data, or `''`.
 */
function migrationText(mixed $data, string $path): string
{
    $value = migrationAt($data, $path);

    return is_string($value) ? $value : '';
}

/**
 * How many records of a model are stored, both versions together.
 */
function migrationRecordCount(Paths $paths, string $modelId): int
{
    $connection = testContainer($paths)->connection();
    $count = $connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('records') . ' WHERE model_id = :model', ['model' => $modelId]);

    return is_numeric($count) ? (int) $count : -1;
}

/**
 * The rows of `schema_migrations`, by migration ID.
 *
 * @return array<string, array<string, mixed>>
 */
function migrationRows(Paths $paths): array
{
    $connection = testContainer($paths)->connection();
    $rows = [];

    foreach ($connection->fetchAll('SELECT * FROM ' . $connection->table('schema_migrations')) as $row) {
        $rows[is_string($row['id'] ?? null) ? $row['id'] : ''] = $row;
    }

    return $rows;
}

/**
 * Starts applying the files as they are now and runs the check.
 */
function migrationCheck(Paths $paths, string $credentials): Response
{
    $hash = jsonText(operation($paths, $credentials, 'schema.changes'), 'hash');
    $started = operation($paths, $credentials, 'schema.apply', ['hash' => $hash]);

    if ($started->getStatusCode() !== 200) {
        return $started;
    }

    return migrationRun($paths, $credentials, jsonText($started, 'job.id'));
}

/**
 * Applies the files as they are now, without a backup, and returns the
 * last answer of `jobs.run`.
 */
function migrationApply(Paths $paths, string $credentials): Response
{
    $checked = migrationCheck($paths, $credentials);
    operation($paths, $credentials, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);

    return migrationRun($paths, $credentials, jsonText($checked, 'job.id'));
}

/**
 * A draft value of a record, as the record editor reads it.
 */
function migrationDraft(Paths $paths, string $credentials, string $recordId, string $apiKey): mixed
{
    return json(operation($paths, $credentials, 'records.get', ['id' => $recordId]), "record.draft.{$apiKey}");
}

it('writes a migration when a field conversion completes, recorded as run where it was written', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => "Line one\nLine two"]);
    $before = jsonText(operation($content->paths, $content->session, 'schema.status'), 'hash');

    $done = migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    $files = migrationFiles($content->paths);
    $name = (string) array_key_first($files);
    $migration = $files[$name];
    $id = migrationText($migration, 'id');
    $text = (string) file_get_contents($content->paths->schema("migrations/{$name}"));
    $row = migrationRows($content->paths)[$id] ?? [];
    $changes = operation($content->paths, $content->session, 'schema.changes');

    expect(json($done, 'job.state'))->toBe('done')
        ->and($files)->toHaveCount(1)
        ->and($id)->toMatch('/^\d{8}T\d{6}Z-[0-9a-f]{8}$/')
        ->and($name)->toStartWith($id . '-convert-news-body-from-longtext-to-text')
        ->and($migration['description'])->toBe('Convert News › Body from longText to text')
        ->and($migration['fromHash'])->toBe($before)
        ->and($migration['toHash'])->toBe(json(operation($content->paths, $content->session, 'schema.status'), 'hash'))
        ->and(array_keys($migration))->toBe(['id', 'createdAt', 'description', 'fromHash', 'toHash', 'steps'])
        ->and($migration['steps'])->toHaveCount(1)
        ->and(migrationAt($migration, 'steps.0'))->toMatchArray(['kind' => 'convertField', 'modelId' => $content->newsModel, 'fieldId' => $content->fields['body'], 'type' => 'text', 'settings' => []])
        ->and(migrationAt($migration, 'steps.0.from'))->toMatchArray(['type' => 'longText', 'apiKey' => 'body'])
        ->and(migrationAt($migration, 'steps.0.to'))->toMatchArray(['type' => 'text', 'apiKey' => 'body'])
        ->and($text)->toBe(CanonicalJson::encode(json_decode($text), pretty: true) . "\n")
        ->and($text)->toContain('"validations": {}')
        ->and(migrationRows($content->paths))->toHaveCount(1)
        ->and($row['job_id'] ?? null)->toBe(json($done, 'job.id'))
        ->and($row['applied_at'] ?? null)->toBeString()
        ->and(json_decode(migrationText($row, 'summary'), true))->toMatchArray(['origin' => 'written'])
        ->and(json($changes, 'migrations'))->toBe([])
        ->and(json($changes, 'inSync'))->toBeTrue();
});

it('writes a migration when translation is turned on or off', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'price' => 3]);

    migrationConvert($content, $content->newsModel, $content->fields['price'], ['localized' => true, 'copyToAll' => true]);
    migrationConvert($content, $content->newsModel, $content->fields['title'], ['localized' => false, 'fromLocale' => 'en']);
    $migrations = array_values(migrationFiles($content->paths));

    expect($migrations)->toHaveCount(2)
        ->and(migrationAt($migrations, '0.description'))->toBe('Turn translation on for News › Price')
        ->and(migrationAt($migrations, '0.steps.0'))->toMatchArray(['kind' => 'translateField', 'fieldId' => $content->fields['price'], 'localized' => true, 'fromLocale' => null, 'copyToAll' => true])
        ->and(migrationAt($migrations, '0.steps.0.from.localized'))->toBeFalse()
        ->and(migrationAt($migrations, '0.steps.0.to.localized'))->toBeTrue()
        ->and(migrationAt($migrations, '1.steps.0'))->toMatchArray(['kind' => 'translateField', 'fieldId' => $content->fields['title'], 'localized' => false, 'fromLocale' => 'en', 'copyToAll' => false])
        ->and(migrationRows($content->paths))->toHaveCount(2);
});

it('deletes a model with its records only when asked, in a job that writes its migration', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One']]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Dos', 'en' => 'Two']], publish: false);

    $refused = operation($content->paths, $content->session, 'models.delete', ['id' => $content->newsModel]);
    $invalid = operation($content->paths, $content->session, 'models.delete', ['id' => $content->newsModel, 'deleteRecords' => 'yes', 'force' => true]);
    $unconfirmed = operation($content->paths, $content->session, 'models.delete', ['id' => $content->newsModel, 'deleteRecords' => true]);
    $mistyped = operation($content->paths, $content->session, 'models.delete', ['id' => $content->newsModel, 'deleteRecords' => true, 'confirm' => 'News']);
    $inUse = operation($content->paths, $content->session, 'models.delete', ['id' => $content->categoryModel, 'deleteRecords' => true, 'confirm' => 'category']);
    $started = operation($content->paths, $content->session, 'models.delete', ['id' => $content->newsModel, 'deleteRecords' => true, 'confirm' => 'news']);
    $again = operation($content->paths, $content->session, 'models.delete', ['id' => $content->newsModel, 'deleteRecords' => true, 'confirm' => 'news']);
    $write = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Tres', 'en' => 'Three']]]);
    $done = migrationRun($content->paths, $content->session, jsonText($started, 'job.id'));
    $models = json(operation($content->paths, $content->session, 'schema.get'), 'models');
    $migration = array_values(migrationFiles($content->paths))[0] ?? [];

    expect(json($refused, 'errors'))->toBe(['id' => 'has_records'])
        ->and(json($invalid, 'errors'))->toBe(['deleteRecords' => 'invalid', 'force' => 'unknown'])
        ->and(json($unconfirmed, 'errors'))->toBe(['confirm' => 'required'])
        ->and(json($mistyped, 'errors'))->toBe(['confirm' => 'mismatch'])
        ->and(json($inUse, 'errors'))->toBe(['id' => 'in_use'])
        ->and(json($started, 'job.kind'))->toBe('models.delete')
        ->and(json($started, 'job.state'))->toBe('converting')
        ->and(json($started, 'job.progress'))->toBe(['processed' => 0, 'total' => 2])
        ->and(json($again, 'reason'))->toBe('conversion_active')
        ->and($write->getStatusCode())->toBe(409)
        ->and(json($write, 'reason'))->toBe('converting')
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.deleted'))->toBe(2)
        ->and(migrationRecordCount($content->paths, $content->newsModel))->toBe(0)
        ->and(is_array($models) ? array_column($models, 'apiKey') : [])->not->toContain('news')
        ->and(migrationAt($migration, 'description'))->toBe('Delete the model News (news) and its records')
        ->and(migrationAt($migration, 'steps.0'))->toMatchArray(['kind' => 'deleteModel', 'modelId' => $content->newsModel, 'apiKey' => 'news'])
        ->and(migrationAt($migration, 'steps.0.from.fields'))->toHaveCount(6)
        ->and(migrationRows($content->paths))->toHaveCount(1);
});

it('lists pending migrations and the changes they cover in another installation', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => "Line one\nLine two"]);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    TemporaryInstallation::copySchema($content->paths, $production);

    $changes = operation($production, $content->session, 'schema.changes');
    $migration = json($changes, 'migrations.0');

    expect(json($changes, 'changes.0'))->toMatchArray(['kind' => 'field.changed', 'needsMigration' => true, 'covered' => true, 'migration' => is_array($migration) ? $migration['id'] : null])
        ->and(json($changes, 'migrations'))->toHaveCount(1)
        ->and($migration)->toMatchArray(['state' => 'pending', 'description' => 'Convert News › Body from longText to text', 'problems' => []])
        ->and(json($changes, 'migrations.0.steps.0'))->toMatchArray([
            'kind' => 'convertField',
            'model' => ['id' => $content->newsModel, 'apiKey' => 'news', 'label' => 'News'],
            'field' => ['id' => $content->fields['body'], 'apiKey' => 'body', 'label' => 'Body'],
            'records' => 1,
        ])
        ->and(json($changes, 'migrations.0.steps.0.from'))->toMatchArray(['type' => 'longText', 'localized' => false])
        ->and(json($changes, 'migrations.0.steps.0.to'))->toBe(['type' => 'text', 'localized' => false, 'settings' => []])
        ->and(json($changes, 'changes.0.details.0'))->toMatchArray(['property' => 'type', 'from' => 'longText', 'to' => 'text', 'toSettings' => []]);
});

it('keeps the values before and after of the first records a migration rewrites, shortened', function (): void {
    $content = ContentFixture::create();
    $long = str_repeat('a', 200);
    $first = $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => "{$long}\nend"]);

    foreach (['Two', 'Three', 'Four'] as $title) {
        $content->record($content->newsModel, ['title' => ['ca' => $title, 'en' => $title], 'body' => "{$title}\nagain"]);
    }

    $content->record($content->newsModel, ['title' => ['ca' => 'Cinc', 'en' => 'Five'], 'body' => 'Kept as it is']);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    TemporaryInstallation::copySchema($content->paths, $production);
    $migration = (string) array_key_first(migrationRows($content->paths));

    $checked = migrationCheck($production, $content->session);
    $examples = json($checked, "job.report.migrationChecks.{$migration}:0.examples");

    expect(json($checked, "job.report.migrationChecks.{$migration}:0.records.changed.count"))->toBe(4)
        ->and(json($checked, "job.report.migrationChecks.{$migration}:0.records.kept.count"))->toBe(1)
        ->and($examples)->toHaveCount(3)
        ->and(json($checked, "job.report.migrationChecks.{$migration}:0.examples.0"))->toBe(['id' => $first, 'from' => str_repeat('a', 160) . '…', 'to' => str_repeat('a', 160) . '…'])
        ->and(json($checked, "job.report.migrationChecks.{$migration}:0.examples.1.to"))->toBe('Two again');
});

it('shows the values of those records only to who may read the model', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => "Private\nnote"]);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    TemporaryInstallation::copySchema($content->paths, $production);
    $migration = (string) array_key_first(migrationRows($content->paths));
    $schemaOnly = jsonText(operation($production, $content->session, 'roles.create', ['name' => 'Schema only', 'permissions' => ['schema.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    $scoped = jsonText(operation($production, $content->session, 'roles.create', [
        'name' => 'Categories',
        'permissions' => ['schema.manage', 'content.manage'],
        'scope' => ['models' => [['modelId' => $content->categoryModel, 'actions' => ['read']]], 'locales' => null],
    ]), 'role.id');
    createUser($production, $schemaOnly, 'grace@example.com');
    createUser($production, $scoped, 'carl@example.com');

    $job = jsonText(migrationCheck($production, $content->session), 'job.id');
    $check = "job.report.migrationChecks.{$migration}:0";
    $read = static fn(string $email, string $operation): mixed => json(operation($production, signIn($production, $email), $operation, $operation === 'jobs.get' ? ['id' => $job] : []), $operation === 'jobs.get' ? $check : 'jobs.0.report.migrationChecks');

    expect(json(operation($production, $content->session, 'jobs.get', ['id' => $job]), "{$check}.examples.0.from"))->toBe("Private\nnote")
        ->and($read('grace@example.com', 'jobs.get'))->not->toHaveKey('examples')
        ->and($read('carl@example.com', 'jobs.get'))->not->toHaveKey('examples')
        ->and($read('carl@example.com', 'jobs.get'))->toHaveKey('records')
        ->and(json_encode($read('carl@example.com', 'jobs.list')))->not->toContain('Private');
});

it('runs a field conversion migration before applying the files, once', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => "Line one\nLine two"]);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    TemporaryInstallation::copySchema($content->paths, $production);
    $migration = (string) array_key_first(migrationRows($content->paths));

    $checked = migrationCheck($production, $content->session);
    $confirmed = operation($production, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);
    $write = operation($production, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($production, $id), 'values' => ['body' => 'Too soon']]);
    $done = migrationRun($production, $content->session, jsonText($checked, 'job.id'));
    $history = operation($production, $content->session, 'schema.history');
    $rows = migrationRows($production);
    $again = operation($production, $content->session, 'schema.apply', ['hash' => jsonText(operation($production, $content->session, 'schema.changes'), 'hash')]);

    expect(json($checked, 'job.state'))->toBe('checked')
        ->and(json($checked, 'job.report.migrations.0.id'))->toBe($migration)
        ->and(json($checked, "job.report.migrationChecks.{$migration}:0.records.changed.count"))->toBe(1)
        ->and(json($checked, 'job.report.invalid.count'))->toBe(0)
        ->and(json($checked, "job.report.migrationChecks.{$migration}:0.examples"))->toBe([['id' => $id, 'from' => "Line one\nLine two", 'to' => 'Line one Line two']])
        ->and(json($confirmed, 'job.report.stage'))->toBe('migrate')
        ->and(json($confirmed, 'job.report.migrateProgress'))->toBe(['processed' => 0, 'total' => 1, 'migration' => null])
        ->and(json($write, 'reason'))->toBe('converting')
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.migrateProgress.processed'))->toBe(1)
        ->and(migrationDraft($production, $content->session, $id, 'body'))->toBe('Line one Line two')
        ->and(json($history, 'applications.0.summary.migrations'))->toHaveCount(1)
        ->and(json($history, 'applications.0.summary.migrations.0'))->toMatchArray([
            'id' => $migration,
            'file' => jsonText($checked, 'job.report.migrations.0.file'),
            'description' => 'Convert News › Body from longText to text',
            'skipped' => false,
        ])
        ->and(json($history, 'applications.0.summary.migrations.0.outcomes'))->toBe([['kept' => 0, 'changed' => 1, 'cleared' => 0]])
        ->and(json($history, 'applications.0.summary.migrations.0.steps.0.kind'))->toBe('convertField')
        ->and(json($history, 'applications.0.summary.migrations.0.steps.0.model.label'))->toBe('News')
        ->and(json($history, 'applications.0.summary.migrations.0.steps.0.field.label'))->toBe('Body')
        ->and(json($history, 'applications.0.summary.migrations.0.steps.0.from.type'))->toBe('longText')
        ->and(json($history, 'applications.0.summary.migrations.0.steps.0.to.type'))->toBe('text')
        ->and(array_keys($rows))->toBe([$migration])
        ->and($rows[$migration]['job_id'])->toBe(jsonText($checked, 'job.id'))
        ->and($rows[$migration]['applied_at'])->toBeString()
        ->and(json_decode(migrationText($rows, "{$migration}.summary"), true))->toBe(['origin' => 'run', 'steps' => [['kept' => 0, 'changed' => 1, 'cleared' => 0]]])
        ->and(json(operation($production, $content->session, 'schema.changes'), 'migrations'))->toBe([])
        ->and(json($again, 'reason'))->toBe('nothing_pending');
});

it('runs the conversion of a block field in another installation, through the records that hold the block', function (): void {
    $content = ContentFixture::create();
    $quote = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote']), 'model.id');
    $author = $content->addField($quote, ['apiKey' => 'author', 'type' => 'text', 'label' => 'Author']);
    $sections = $content->addField($content->newsModel, ['apiKey' => 'sections', 'type' => 'blocks', 'label' => 'Sections', 'settings' => ['models' => [$quote]]]);
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'sections' => [['type' => 'quote', 'values' => ['author' => 'Ada Lovelace']]]]);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $quote, $author, ['type' => 'slug']);
    TemporaryInstallation::copySchema($content->paths, $production);
    $migration = (string) array_key_first(migrationRows($content->paths));

    $changes = operation($production, $content->session, 'schema.changes');
    $checked = migrationCheck($production, $content->session);
    operation($production, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);
    $done = migrationRun($production, $content->session, jsonText($checked, 'job.id'));
    $record = testContainer($production)->records()->find($id) ?? throw new LogicException('No record.');

    expect(migrationAt(array_values(migrationFiles($content->paths))[0] ?? null, 'steps.0.modelId'))->toBe($quote)
        ->and(json($changes, 'migrations.0.steps.0.records'))->toBe(1)
        ->and(json($changes, 'changes.0.covered'))->toBeTrue()
        ->and(json($checked, "job.report.migrationChecks.{$migration}:0.records.changed.count"))->toBe(1)
        ->and(json($checked, "job.report.migrationChecks.{$migration}:0.examples"))->toBe([['id' => $id, 'from' => 'Ada Lovelace', 'to' => 'ada-lovelace']])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.migrateProgress'))->toBe(['processed' => 1, 'total' => 1, 'migration' => $migration])
        ->and(json_decode(migrationText(migrationRows($production), "{$migration}.models"), true))->toBe([$content->newsModel])
        ->and(migrationAt($record->draft, "{$sections}.0.values.{$author}"))->toBe('ada-lovelace')
        ->and(migrationAt($record->published, "{$sections}.0.values.{$author}"))->toBe('ada-lovelace');
});

it('runs translation migrations in another installation', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'price' => 3]);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['price'], ['localized' => true, 'copyToAll' => true]);
    migrationConvert($content, $content->newsModel, $content->fields['title'], ['localized' => false, 'fromLocale' => 'en']);
    TemporaryInstallation::copySchema($content->paths, $production);

    $done = migrationApply($production, $content->session);

    expect(json($done, 'job.state'))->toBe('done')
        ->and(migrationDraft($production, $content->session, $id, 'price'))->toBe(['ca' => 3, 'en' => 3, 'es' => 3])
        ->and(migrationDraft($production, $content->session, $id, 'title'))->toBe('One')
        ->and(json(operation($production, $content->session, 'schema.history'), 'applications.0.summary.migrations'))->toHaveCount(2)
        ->and(migrationRows($production))->toHaveCount(2);
});

it('deletes the records of a removed model in another installation', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One']]);
    $production = TemporaryInstallation::copy($content->paths);
    // Records written in production only go too.
    operation($production, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Dos', 'en' => 'Two']]]);
    $started = operation($content->paths, $content->session, 'models.delete', ['id' => $content->newsModel, 'deleteRecords' => true, 'confirm' => 'news']);
    migrationRun($content->paths, $content->session, jsonText($started, 'job.id'));
    TemporaryInstallation::copySchema($content->paths, $production);

    $changes = operation($production, $content->session, 'schema.changes');
    $checked = migrationCheck($production, $content->session);
    $key = jsonText($checked, 'job.report.migrations.0.id') . ':0';
    operation($production, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);
    $done = migrationRun($production, $content->session, jsonText($checked, 'job.id'));

    expect(json($changes, 'changes'))->toHaveCount(1)
        ->and(json($changes, 'changes.0'))->toMatchArray(['kind' => 'model.removed', 'needsMigration' => true, 'covered' => true])
        ->and(json($checked, "job.report.migrationChecks.{$key}.deleted.count"))->toBe(2)
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json(operation($production, $content->session, 'schema.history'), 'applications.0.summary.migrations.0.outcomes'))->toBe([['deleted' => 2]])
        ->and(migrationRecordCount($production, $content->newsModel))->toBe(0)
        ->and($production->schema('models/news.json'))->not->toBeFile();
});

it('refuses migrations whose steps do not match the applied schema', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => 'Hola']);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    TemporaryInstallation::copySchema($content->paths, $production);
    $path = (glob($production->schema('migrations/*.json')) ?: [''])[0];
    // Written for a field that was HTML where the migration was made.
    file_put_contents($path, str_replace('"format": "plain"', '"format": "html"', (string) file_get_contents($path)));

    $changes = operation($production, $content->session, 'schema.changes');
    $refused = operation($production, $content->session, 'schema.apply', ['hash' => jsonText($changes, 'hash')]);

    expect(json($changes, 'migrations.0.problems.0'))->toMatchArray([
        'step' => 0,
        'code' => 'field_differs',
        'expected' => ['type' => 'longText', 'localized' => false, 'settings' => ['format' => 'html']],
        'found' => ['type' => 'longText', 'localized' => false, 'settings' => ['format' => 'plain']],
    ])
        ->and($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'reason'))->toBe('migration_mismatch')
        ->and(json($refused, 'migrations.0.id'))->toBe(json($changes, 'migrations.0.id'))
        ->and(json($refused, 'migrations.0.problems.0.code'))->toBe('field_differs');
});

it('refuses migrations that do not lead to the files', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => 'Hola']);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    operation($content->paths, $content->session, 'fields.delete', ['modelId' => $content->newsModel, 'id' => $content->fields['body']]);
    TemporaryInstallation::copySchema($content->paths, $production);

    $changes = operation($production, $content->session, 'schema.changes');

    expect(json($changes, 'migrations.0.problems'))->toBe([[
        'step' => 0,
        'code' => 'files_differ',
        'expected' => ['type' => 'text', 'localized' => false, 'settings' => []],
        'found' => null,
    ]]);
});

it('still refuses a change that needs a migration none covers', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => 'Hola']);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    TemporaryInstallation::copySchema($content->paths, $production);

    foreach (glob($production->schema('migrations/*.json')) ?: [] as $path) {
        unlink($path);
    }

    $changes = operation($production, $content->session, 'schema.changes');
    $refused = operation($production, $content->session, 'schema.apply', ['hash' => jsonText($changes, 'hash')]);

    expect(json($changes, 'changes.0'))->toMatchArray(['needsMigration' => true, 'covered' => false, 'migration' => null])
        ->and(json($refused, 'reason'))->toBe('needs_migration')
        ->and(json($refused, 'changes.0.kind'))->toBe('field.changed');
});

it('refuses to confirm while a migration would make unique values clash', function (): void {
    $content = ContentFixture::create();
    $field = $content->addField($content->categoryModel, ['apiKey' => 'code', 'type' => 'text', 'label' => 'Code', 'validations' => ['unique' => true]]);
    $content->record($content->categoryModel, ['name' => 'Tech', 'code' => 'Tech']);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->categoryModel, $field, ['type' => 'slug']);
    TemporaryInstallation::copySchema($content->paths, $production);
    // Different texts in production that make the same slug.
    operation($production, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Other', 'code' => 'tech!']]);

    $checked = migrationCheck($production, $content->session);
    $key = jsonText($checked, 'job.report.migrations.0.id') . ':0';
    $refused = operation($production, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);

    expect(json($checked, "job.report.migrationChecks.{$key}.uniqueConflicts.count"))->toBe(1)
        ->and($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'reason'))->toBe('has_duplicates');
});

it('refuses to confirm a check that a write to a migrated model made stale', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => 'Hola']);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    TemporaryInstallation::copySchema($content->paths, $production);

    $checked = migrationCheck($production, $content->session);
    operation($production, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($production, $id), 'values' => ['title' => ['ca' => 'Dos', 'en' => 'Two']]]);
    $refused = operation($production, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);

    expect(json($refused, 'reason'))->toBe('stale_check');
});

it('resumes from the first migration not run after an apply fails midway', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => "Line one\nLine two", 'price' => 3]);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    migrationConvert($content, $content->newsModel, $content->fields['price'], ['localized' => true]);
    TemporaryInstallation::copySchema($content->paths, $production);
    [$first, $second] = array_keys(migrationRows($content->paths));

    $checked = migrationCheck($production, $content->session);
    $jobId = jsonText($checked, 'job.id');
    operation($production, $content->session, 'jobs.confirm', ['id' => $jobId]);
    $ranFirst = operation($production, $content->session, 'jobs.run', ['id' => $jobId]);
    // A broken file arrives before the second migration runs.
    file_put_contents($production->schema('migrations/broken.json'), '{');
    $failed = migrationRun($production, $content->session, $jobId);
    $between = operation($production, $content->session, 'schema.changes');
    $locked = operation($production, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($production, $id), 'values' => ['title' => ['ca' => 'Dos', 'en' => 'Two']]]);
    $migrating = json(operation($production, $content->session, 'schema.get'), 'migrating');
    unlink($production->schema('migrations/broken.json'));
    $resumed = migrationCheck($production, $content->session);
    operation($production, $content->session, 'jobs.confirm', ['id' => jsonText($resumed, 'job.id')]);
    $done = migrationRun($production, $content->session, jsonText($resumed, 'job.id'));
    $rows = migrationRows($production);
    $unlocked = operation($production, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($production, $id), 'values' => ['title' => ['ca' => 'Dos', 'en' => 'Two']]]);

    expect(json($ranFirst, 'job.report.migrateProgress.migration'))->toBe($first)
        ->and($locked->getStatusCode())->toBe(409)
        ->and(json($locked, 'reason'))->toBe('migration_waiting')
        ->and($migrating)->toBe([$content->newsModel])
        ->and($unlocked->getStatusCode())->toBe(200)
        ->and(json(operation($production, $content->session, 'schema.get'), 'migrating'))->toBe([])
        ->and(json($failed, 'job.state'))->toBe('failed')
        ->and(json($failed, 'job.error'))->toBe('files_invalid')
        ->and(json($between, 'valid'))->toBeFalse()
        ->and(array_column((array) json($resumed, 'job.report.migrations'), 'state', 'id'))->toBe([$first => 'waiting', $second => 'pending'])
        ->and(array_keys((array) json($resumed, 'job.report.migrationChecks')))->toBe(["{$second}:0"])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and($rows[$first]['job_id'])->toBe($jobId)
        ->and($rows[$second]['job_id'])->toBe(jsonText($resumed, 'job.id'))
        ->and(migrationDraft($production, $content->session, $id, 'body'))->toBe('Line one Line two')
        ->and(migrationDraft($production, $content->session, $id, 'price'))->toBe(['ca' => 3])
        ->and(array_column((array) json(operation($production, $content->session, 'schema.history'), 'applications.0.summary.migrations'), 'id'))->toBe([$first, $second]);
});

it('records the migrations of an installation that applied nothing yet without running them', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => 'Hola']);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    $fresh = TemporaryInstallation::create(installed: true);
    createUser($fresh, Role::Developer);
    $session = signIn($fresh);
    TemporaryInstallation::copySchema($content->paths, $fresh);

    $changes = operation($fresh, $session, 'schema.changes');
    $done = migrationApply($fresh, $session);
    $rows = migrationRows($fresh);

    expect(json($changes, 'migrations.0.state'))->toBe('skipped')
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json(operation($fresh, $session, 'schema.history'), 'applications.0.summary.migrations.0.skipped'))->toBeTrue()
        ->and(json(operation($fresh, $session, 'schema.history'), 'applications.0.summary.migrations.0.outcomes'))->toBe([null])
        ->and(json_decode(migrationText(array_values($rows), '0.summary'), true))->toBe(['origin' => 'skipped'])
        ->and(json(operation($fresh, $session, 'schema.changes'), 'migrations'))->toBe([]);
});

/**
 * Creates a record in an installation and returns its ID.
 *
 * @param  array<string, mixed>  $values
 */
function migrationRecord(Paths $paths, string $credentials, string $modelId, array $values): string
{
    return jsonText(operation($paths, $credentials, 'records.create', ['modelId' => $modelId, 'values' => $values]), 'record.id');
}

it('writes a migration when translation changes on a model without records, and runs it where there are records', function (): void {
    $content = ContentFixture::create();
    $production = TemporaryInstallation::copy($content->paths);
    $id = migrationRecord($production, $content->session, $content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'price' => 3]);

    $updated = operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $content->fields['price'], 'localized' => true]);
    $migration = array_values(migrationFiles($content->paths))[0] ?? [];
    $row = array_values(migrationRows($content->paths))[0] ?? [];
    TemporaryInstallation::copySchema($content->paths, $production);
    $changes = operation($production, $content->session, 'schema.changes');
    $done = migrationApply($production, $content->session);

    expect($updated->getStatusCode())->toBe(200)
        ->and(migrationAt($migration, 'description'))->toBe('Turn translation on for News › Price')
        ->and(migrationAt($migration, 'steps.0'))->toMatchArray(['kind' => 'translateField', 'localized' => true, 'fromLocale' => null, 'copyToAll' => false])
        ->and(array_key_exists('job_id', $row) && $row['job_id'] === null)->toBeTrue()
        ->and($row['applied_at'] ?? null)->toBeString()
        ->and(json($changes, 'changes.0'))->toMatchArray(['needsMigration' => true, 'covered' => true])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(migrationDraft($production, $content->session, $id, 'price'))->toBe(['ca' => 3]);
});

it('writes a migration when a model without records is deleted, and deletes its records where there are some', function (): void {
    $content = ContentFixture::create();
    $production = TemporaryInstallation::copy($content->paths);
    migrationRecord($production, $content->session, $content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One']]);

    $deleted = operation($content->paths, $content->session, 'models.delete', ['id' => $content->newsModel]);
    $migration = array_values(migrationFiles($content->paths))[0] ?? [];
    TemporaryInstallation::copySchema($content->paths, $production);
    $checked = migrationCheck($production, $content->session);
    $key = jsonText($checked, 'job.report.migrations.0.id') . ':0';
    operation($production, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);
    $done = migrationRun($production, $content->session, jsonText($checked, 'job.id'));

    expect(json($deleted, 'deleted'))->toBe($content->newsModel)
        ->and(migrationAt($migration, 'steps.0'))->toMatchArray(['kind' => 'deleteModel', 'modelId' => $content->newsModel, 'apiKey' => 'news'])
        ->and(migrationRows($content->paths))->toHaveCount(1)
        ->and(json($checked, "job.report.migrationChecks.{$key}.deleted.count"))->toBe(1)
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(migrationRecordCount($production, $content->newsModel))->toBe(0);
});

it('converts where there are records a field converted where there were none', function (): void {
    $content = ContentFixture::create();
    $production = TemporaryInstallation::copy($content->paths);
    $id = migrationRecord($production, $content->session, $content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => "Line one\nLine two"]);

    $converted = migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    TemporaryInstallation::copySchema($content->paths, $production);
    $done = migrationApply($production, $content->session);

    expect(json($converted, 'job.state'))->toBe('done')
        ->and(migrationFiles($content->paths))->toHaveCount(1)
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(migrationDraft($production, $content->session, $id, 'body'))->toBe('Line one Line two');
});

it('leaves out the steps on what another installation never applied', function (): void {
    $content = ContentFixture::create();
    $production = TemporaryInstallation::copy($content->paths);
    $draft = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'draft', 'kind' => 'collection', 'label' => 'Drafts']), 'model.id');
    operation($content->paths, $content->session, 'models.delete', ['id' => $draft]);
    $kicker = $content->addField($content->newsModel, ['apiKey' => 'kicker', 'type' => 'text', 'label' => 'Kicker']);
    operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $kicker, 'localized' => true]);
    TemporaryInstallation::copySchema($content->paths, $production);

    $changes = operation($production, $content->session, 'schema.changes');
    $done = migrationApply($production, $content->session);

    expect(array_column((array) json($changes, 'migrations'), 'problems'))->toBe([[], []])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(migrationRows($production))->toHaveCount(2)
        ->and(json(operation($production, $content->session, 'schema.changes'), 'migrations'))->toBe([])
        ->and(json(operation($production, $content->session, 'schema.status'), 'inSync'))->toBeTrue();
});

it('changes a type only by converting, and never a model kind', function (): void {
    $content = ContentFixture::create();

    $type = operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $content->fields['body'], 'type' => 'text']);
    $kind = operation($content->paths, $content->session, 'models.update', ['id' => $content->newsModel, 'kind' => 'singleton']);

    expect(json($type, 'errors'))->toBe(['type' => 'immutable'])
        ->and(json($kind, 'errors'))->toBe(['kind' => 'immutable'])
        ->and(migrationFiles($content->paths))->toBe([]);
});

it('checks the settings a migration converts to against the files, which may add what they name', function (): void {
    $content = ContentFixture::create();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One']]);
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    operation($content->paths, $content->session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['category' => $category]]);
    $production = TemporaryInstallation::copy($content->paths);
    $topic = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'topic', 'kind' => 'collection', 'label' => 'Topics']), 'model.id');
    $headline = $content->addField($content->categoryModel, ['apiKey' => 'headline', 'type' => 'text', 'label' => 'Headline']);
    migrationConvert($content, $content->newsModel, $content->fields['category'], ['type' => 'relations', 'settings' => ['models' => [$content->categoryModel, $topic]]]);
    migrationConvert($content, $content->categoryModel, $content->fields['name'], ['type' => 'slug', 'settings' => ['source' => $headline]]);
    TemporaryInstallation::copySchema($content->paths, $production);

    $changes = operation($production, $content->session, 'schema.changes');
    $done = migrationApply($production, $content->session);

    expect(array_column((array) json($changes, 'migrations'), 'problems'))->toBe([[], []])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(migrationDraft($production, $content->session, $news, 'category'))->toBe([$category])
        ->and(migrationDraft($production, $content->session, $category, 'name'))->toBe('tech');
});

it('refuses to confirm when a pending migration changed after the check', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => 'Hola']);
    $production = TemporaryInstallation::copy($content->paths);
    migrationConvert($content, $content->newsModel, $content->fields['body'], ['type' => 'text']);
    TemporaryInstallation::copySchema($content->paths, $production);

    $checked = migrationCheck($production, $content->session);
    $path = (glob($production->schema('migrations/*.json')) ?: [''])[0];
    file_put_contents($path, str_replace('"description": "Convert', '"description": "Rewrite', (string) file_get_contents($path)));
    $refused = operation($production, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);

    expect(json($refused, 'reason'))->toBe('files_changed');
});
