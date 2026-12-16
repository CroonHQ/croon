<?php

declare(strict_types=1);

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\Environment;
use Croon\Config\SchemaEditing;
use Croon\Paths;
use Croon\Schema\Locale;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * Edits a schema file's JSON as a pull or an upload would, without applying it.
 *
 * @param  callable(array<mixed>): array<mixed>  $edit
 */
function editAppliedFile(Paths $paths, string $file, callable $edit): void
{
    $path = $paths->schema($file);
    $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
    file_put_contents($path, json_encode($edit(is_array($data) ? $data : []), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
}

/**
 * Changes a property of one field of a model file.
 */
function editAppliedField(Paths $paths, string $model, string $apiKey, string $property, mixed $value): void
{
    editAppliedFile($paths, "models/{$model}.json", static function (array $data) use ($apiKey, $property, $value): array {
        $fields = is_array($data['fields'] ?? null) ? $data['fields'] : [];

        foreach ($fields as $index => $field) {
            if (is_array($field) && ($field['apiKey'] ?? null) === $apiKey) {
                $field[$property] = $value;
                $fields[$index] = $field;
            }
        }

        $data['fields'] = $fields;

        return $data;
    });
}

/**
 * Writes the installation's config.php again in `$environment`, or with
 * `$editing`.
 */
function setApplyConfig(Paths $paths, ?Environment $environment = null, ?SchemaEditing $editing = null): void
{
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $environment ?? $config->environment, $editing ?? $config->schemaEditing, $config->secret, $config->database));
}

/**
 * The files' hash `schema.changes` answers, as a reviewer sees it.
 */
function reviewedHash(Paths $paths, string $credentials): string
{
    return jsonText(operation($paths, $credentials, 'schema.changes'), 'hash');
}

/**
 * Runs a job until it stops running, and returns its answer.
 */
function runApplyJob(Paths $paths, string $credentials, string $id): Response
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
 * Starts applying the files as they are now and runs the check.
 */
function checkApply(Paths $paths, string $credentials): Response
{
    $started = operation($paths, $credentials, 'schema.apply', ['hash' => reviewedHash($paths, $credentials)]);

    if ($started->getStatusCode() !== 200) {
        throw new LogicException('schema.apply failed: ' . $started->getContent());
    }

    return runApplyJob($paths, $credentials, jsonText($started, 'job.id'));
}

/**
 * Makes a finished backup and returns its name.
 */
function backupForApply(Paths $paths, string $credentials): string
{
    $job = operation($paths, $credentials, 'backups.create');

    for ($run = 0; $run < 50 && json($job, 'job.state') === 'converting'; $run++) {
        $job = operation($paths, $credentials, 'backups.run', ['id' => jsonText($job, 'job.id')]);
    }

    return jsonText($job, 'job.report.file');
}

/**
 * Applies the files as they are now, without a backup, and returns the last answer of `jobs.run`.
 */
function applyNow(Paths $paths, string $credentials): Response
{
    $checked = checkApply($paths, $credentials);
    operation($paths, $credentials, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);

    return runApplyJob($paths, $credentials, jsonText($checked, 'job.id'));
}

function storedPendingFlag(Paths $paths, string $recordId): int
{
    $connection = testContainer($paths)->connection();
    $value = $connection->fetchValue('SELECT pending FROM ' . $connection->table('records') . ' WHERE id = :id', ['id' => $recordId]);

    return is_numeric($value) ? (int) $value : -1;
}

it('applies pending changes in development without a backup, and keeps their history', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $before = json(operation($content->paths, $content->session, 'schema.status'), 'appliedHash');
    editAppliedField($content->paths, 'category', 'name', 'apiKey', 'title');
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $hash = reviewedHash($content->paths, $content->session);

    $started = operation($content->paths, $content->session, 'schema.apply', ['hash' => $hash]);
    $checked = runApplyJob($content->paths, $content->session, jsonText($started, 'job.id'));
    $confirmed = operation($content->paths, $content->session, 'jobs.confirm', ['id' => jsonText($started, 'job.id')]);
    $done = runApplyJob($content->paths, $content->session, jsonText($started, 'job.id'));
    $history = operation($content->paths, $content->session, 'schema.history');
    $site = $content->get('/api/content/category');

    expect($started->getStatusCode())->toBe(200)
        ->and(json($started, 'job.kind'))->toBe('schema.apply')
        ->and(json($started, 'job.state'))->toBe('checking')
        ->and(json($started, 'job.input'))->toBe(['hash' => $hash])
        ->and(json($checked, 'job.state'))->toBe('checked')
        ->and(json($checked, 'job.report.environment'))->toBe('development')
        ->and(json($checked, 'job.report.backupRequired'))->toBeFalse()
        ->and(array_column((array) json($checked, 'job.report.changes'), 'kind'))->toBe(['model.changed', 'field.changed'])
        ->and(json($checked, 'job.report.invalid.count'))->toBe(0)
        ->and(json($confirmed, 'job.state'))->toBe('converting')
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeTrue()
        ->and(json(operation($content->paths, $content->session, 'schema.changes'), 'changes'))->toBe([])
        ->and(json($site, 'data.0'))->toMatchArray(['id' => $tech, 'title' => 'Tech'])
        ->and(json($history, 'applications.0'))->toMatchArray([
            'jobId' => jsonText($started, 'job.id'),
            'environment' => 'development',
            'fromHash' => $before,
            'toHash' => $hash,
            'backup' => null,
            'invalidRecords' => 0,
        ])
        ->and(json($history, 'applications.0.actor'))->toMatchArray(['type' => 'user', 'name' => 'Test Admin'])
        ->and(json($history, 'applications.0.summary.origin'))->toBe('apply')
        ->and(json($history, 'applications.0.summary.counts'))->toBe(['model.changed' => 1, 'field.changed' => 1])
        ->and(json($history, 'applications.0.summary.changes.1.field.apiKey'))->toBe('title')
        ->and(json($history, 'next'))->toBeNull();
});

it('counts the records a change leaves invalid, by model and field', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One']]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Dos', 'en' => 'Two']], publish: false);
    $content->record($content->newsModel, ['title' => ['ca' => 'Tres', 'en' => 'Three'], 'price' => 3]);
    editAppliedField($content->paths, 'news', 'price', 'required', true);

    $checked = checkApply($content->paths, $content->session);
    operation($content->paths, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);
    runApplyJob($content->paths, $content->session, jsonText($checked, 'job.id'));

    expect(json($checked, 'job.state'))->toBe('checked')
        ->and(json($checked, 'job.progress'))->toBe(['processed' => 3, 'total' => 3])
        ->and(json($checked, 'job.report.invalid.count'))->toBe(2)
        ->and(json($checked, 'job.report.invalid.samples'))->toHaveCount(2)
        ->and(json($checked, 'job.report.invalid.models'))->toBe([
            ['id' => $content->newsModel, 'apiKey' => 'news', 'label' => 'News', 'count' => 2, 'fields' => ['price' => 2]],
        ])
        ->and(json(operation($content->paths, $content->session, 'schema.history'), 'applications.0.invalidRecords'))->toBe(2);
});

it('requires a backup made for the apply outside development', function (Environment $environment): void {
    $content = ContentFixture::create();
    $old = backupForApply($content->paths, $content->session);
    // A backup made before the apply started (its summary dated earlier, as one from yesterday).
    $summary = $content->paths->storage('backups/' . $old . '.json');
    $made = json_decode((string) file_get_contents($summary), true, 8, JSON_THROW_ON_ERROR);
    file_put_contents($summary, json_encode(['createdAt' => '2026-01-01T00:00:00Z'] + (is_array($made) ? $made : []), JSON_THROW_ON_ERROR));
    setApplyConfig($content->paths, $environment, SchemaEditing::Locked);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);

    $checked = checkApply($content->paths, $content->session);
    $id = jsonText($checked, 'job.id');
    $without = operation($content->paths, $content->session, 'jobs.confirm', ['id' => $id]);
    $stale = operation($content->paths, $content->session, 'jobs.confirm', ['id' => $id, 'backup' => $old]);
    $missing = operation($content->paths, $content->session, 'jobs.confirm', ['id' => $id, 'backup' => 'backup-20260101-000000-abcdef.zip']);
    $fresh = backupForApply($content->paths, $content->session);
    $confirmed = operation($content->paths, $content->session, 'jobs.confirm', ['id' => $id, 'backup' => $fresh]);
    $done = runApplyJob($content->paths, $content->session, $id);

    expect(json($checked, 'job.report.backupRequired'))->toBeTrue()
        ->and(json($checked, 'job.report.environment'))->toBe($environment->value)
        ->and($without->getStatusCode())->toBe(409)
        ->and(json($without, 'reason'))->toBe('backup_required')
        ->and(json($stale, 'reason'))->toBe('backup_required')
        ->and(json($missing, 'reason'))->toBe('backup_required')
        ->and(json($confirmed, 'job.state'))->toBe('converting')
        ->and(json($confirmed, 'job.report.backup'))->toBe($fresh)
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json(operation($content->paths, $content->session, 'schema.history'), 'applications.0'))->toMatchArray(['environment' => $environment->value, 'backup' => $fresh]);
})->with([Environment::Staging, Environment::Production]);

it('refuses to apply files other than the ones reviewed', function (): void {
    $content = ContentFixture::create();
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $hash = reviewedHash($content->paths, $content->session);

    $wrong = operation($content->paths, $content->session, 'schema.apply', ['hash' => str_repeat('a', 64)]);
    $checked = checkApply($content->paths, $content->session);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Subjects'] + $data);
    $confirm = operation($content->paths, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);

    expect($wrong->getStatusCode())->toBe(409)
        ->and(json($wrong, 'reason'))->toBe('files_changed')
        ->and(json($wrong, 'hash'))->toBe($hash)
        ->and($confirm->getStatusCode())->toBe(409)
        ->and(json($confirm, 'reason'))->toBe('files_changed')
        ->and(operation($content->paths, $content->session, 'schema.apply', ['hash' => 'nope'])->getStatusCode())->toBe(422)
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeFalse();
});

it('refuses changes that need a migration, listing them', function (callable $edit, string $kind): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One']]);
    $edit($content);

    $refused = operation($content->paths, $content->session, 'schema.apply', ['hash' => reviewedHash($content->paths, $content->session)]);
    $changes = json(operation($content->paths, $content->session, 'schema.changes'), 'changes');

    expect($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'reason'))->toBe('needs_migration')
        ->and(json($refused, 'changes.0.kind'))->toBe($kind)
        ->and(json($refused, 'changes.0.needsMigration'))->toBeTrue()
        ->and(array_filter((array) $changes, static fn(mixed $change): bool => is_array($change) && $change['needsMigration'] === true))->toHaveCount(1)
        ->and(json(operation($content->paths, $content->session, 'jobs.list'), 'jobs'))->toBe([]);
})->with([
    'a type change' => [static function (ContentFixture $content): void {
        editAppliedField($content->paths, 'news', 'featured', 'type', 'text');
        editAppliedField($content->paths, 'news', 'featured', 'presentation', ['editor' => 'input']);
    }, 'field.changed'],
    'a translation change' => [static fn(ContentFixture $content) => editAppliedField($content->paths, 'news', 'price', 'localized', true), 'field.changed'],
    'a model removed with records' => [static fn(ContentFixture $content) => unlink($content->paths->schema('models/news.json')), 'model.removed'],
]);

it('keeps a yes or no a schema file marks required in sync, needing no value', function (): void {
    $content = ContentFixture::create();
    editAppliedField($content->paths, 'news', 'featured', 'required', true);
    $started = operation($content->paths, $content->session, 'schema.apply', ['hash' => reviewedHash($content->paths, $content->session)]);
    runApplyJob($content->paths, $content->session, jsonText($started, 'job.id'));
    operation($content->paths, $content->session, 'jobs.confirm', ['id' => jsonText($started, 'job.id')]);
    runApplyJob($content->paths, $content->session, jsonText($started, 'job.id'));

    $created = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'featured' => null]]);
    $published = operation($content->paths, $content->session, 'records.publish', ['id' => json($created, 'record.id')]);
    $label = operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $content->fields['featured'], 'label' => 'Highlighted']);

    expect(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeTrue()
        ->and($published->getStatusCode())->toBe(200)
        // Its next change drops the mark it can no longer have.
        ->and(json($label, 'field.required'))->toBeFalse();
});

it('applies a model removed without records', function (): void {
    $content = ContentFixture::create();
    unlink($content->paths->schema('models/home.json'));

    $changes = operation($content->paths, $content->session, 'schema.changes');
    $done = applyNow($content->paths, $content->session);

    expect(json($changes, 'changes.0.kind'))->toBe('model.removed')
        ->and(json($changes, 'changes.0.needsMigration'))->toBeFalse()
        ->and(json($done, 'job.state'))->toBe('done')
        ->and($content->get('/api/content/home')->getStatusCode())->toBe(404);
});

it('refuses to apply when nothing is pending or the files are invalid', function (): void {
    $content = ContentFixture::create();
    $nothing = operation($content->paths, $content->session, 'schema.apply', ['hash' => reviewedHash($content->paths, $content->session)]);
    file_put_contents($content->paths->schema('models/broken.json'), '{');
    $invalid = operation($content->paths, $content->session, 'schema.apply', ['hash' => str_repeat('a', 64)]);

    expect($nothing->getStatusCode())->toBe(409)
        ->and(json($nothing, 'reason'))->toBe('nothing_pending')
        ->and($invalid->getStatusCode())->toBe(409)
        ->and(json($invalid, 'reason'))->toBe('files_invalid')
        ->and(json($invalid, 'schemaErrors'))->toBe(['models/broken.json' => 'invalid_json']);
});

it('answers files_invalid, with the errors and their lines, whatever hash it is sent', function (?array $input): void {
    $content = ContentFixture::create();
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics', 'surprise' => true] + $data);

    /** @var array<string, mixed> $sent */
    $sent = $input ?? [];
    $response = operation($content->paths, $content->session, 'schema.apply', $sent);

    expect($response->getStatusCode())->toBe(409)
        ->and(json($response, 'reason'))->toBe('files_invalid')
        ->and(array_keys((array) json($response, 'schemaErrors')))->not->toBe([])
        ->and(json($response, 'schemaErrorLines'))->toBeArray();
})->with([
    'no hash' => [null],
    'null' => [['hash' => null]],
    'empty' => [['hash' => '']],
    'malformed' => [['hash' => 'nope']],
    'well formed' => [['hash' => str_repeat('a', 64)]],
]);

it('asks for the hash once the files are valid', function (): void {
    $content = ContentFixture::create();
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);

    expect(json(operation($content->paths, $content->session, 'schema.apply'), 'errors.hash'))->toBe('required')
        ->and(json(operation($content->paths, $content->session, 'schema.apply', ['hash' => 'nope']), 'errors.hash'))->toBe('invalid');
});

it('stores again which records are pending when applying changes the languages', function (): void {
    $content = ContentFixture::create();
    $content->localeStatuses(['es' => 'public']);
    $id = $content->record($content->categoryModel, ['name' => 'Tech'], locales: ['ca', 'es']);
    operation($content->paths, $content->session, 'locales.update', ['locales' => [
        ['code' => 'ca', 'name' => 'Català', 'status' => 'public'],
        ['code' => 'en', 'name' => 'English', 'status' => 'public'],
    ]]);
    // Without Spanish, a save drops it from the draft: the versions read the same.
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['name' => 'Tech']]);
    $without = storedPendingFlag($content->paths, $id);
    editAppliedFile($content->paths, 'project.json', static function (array $data): array {
        $locales = is_array($data['locales'] ?? null) ? $data['locales'] : [];
        $locales[] = ['code' => 'es', 'name' => 'Español', 'status' => 'public'];

        return ['locales' => $locales] + $data;
    });

    $done = applyNow($content->paths, $content->session);

    expect($without)->toBe(0)
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(storedPendingFlag($content->paths, $id))->toBe(1);
});

it('lets only those who manage the schema apply changes', function (): void {
    $content = ContentFixture::create();
    createUser($content->paths, Role::Editor, 'eve@example.com');
    $editor = signIn($content->paths, 'eve@example.com');
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $hash = reviewedHash($content->paths, $content->session);

    expect(operation($content->paths, $editor, 'schema.apply', ['hash' => $hash])->getStatusCode())->toBe(403)
        ->and(operation($content->paths, $editor, 'schema.history')->getStatusCode())->toBe(403);
});

it('applies on a locked installation, also with an API token', function (): void {
    $content = ContentFixture::create();
    $token = jsonText(operation($content->paths, $content->session, 'tokens.create', ['name' => 'Deploy', 'role' => 'admin']), 'secret');
    setApplyConfig($content->paths, editing: SchemaEditing::Locked);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);

    $done = applyNow($content->paths, $token);

    expect(json($done, 'job.state'))->toBe('done')
        ->and(json(operation($content->paths, $token, 'schema.status'), 'inSync'))->toBeTrue()
        ->and(json(operation($content->paths, $token, 'schema.history'), 'applications.0.actor'))->toMatchArray(['type' => 'token', 'name' => 'Deploy']);
});

it('reads an entry of the history kept before its origin was as an apply', function (): void {
    $content = ContentFixture::create();
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    applyNow($content->paths, $content->session);
    $connection = testContainer($content->paths)->connection();
    $table = $connection->table('schema_applications');
    $connection->execute("UPDATE {$table} SET summary = :summary", ['summary' => '{"baseline":"known","counts":{"model.changed":1},"changes":[]}']);

    expect(json(operation($content->paths, $content->session, 'schema.history'), 'applications.0.summary'))->toMatchArray(['origin' => 'apply', 'counts' => ['model.changed' => 1]]);
});

it('pages through the history, newest first', function (): void {
    $content = ContentFixture::create();

    foreach (['One', 'Two', 'Three'] as $label) {
        editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => $label] + $data);
        applyNow($content->paths, $content->session);
    }

    $first = operation($content->paths, $content->session, 'schema.history', ['limit' => 2]);
    $second = operation($content->paths, $content->session, 'schema.history', ['limit' => 2, 'before' => json($first, 'next')]);

    expect(array_column((array) json($first, 'applications'), 'toHash'))->toHaveCount(2)
        ->and(json($first, 'next'))->toBe(json($first, 'applications.1.id'))
        ->and(json($second, 'applications'))->toHaveCount(1)
        ->and(json($second, 'next'))->toBeNull()
        ->and(json($first, 'applications.0.toHash'))->toBe(json(operation($content->paths, $content->session, 'schema.status'), 'hash'));
});

it('refuses panel edits on an installation that applied nothing yet until the uploaded files are applied', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Developer);
    $session = signIn($paths);
    testContainer($paths)->schemaFiles()->save(new Schema(), new Schema(
        [new Model('m_news00000000', 'news', ModelKind::Collection, 'News', '')],
        [new Locale('ca', 'Català')],
    ));

    $refused = operation($paths, $session, 'models.create', ['apiKey' => 'author', 'kind' => 'collection', 'label' => 'Authors']);
    applyNow($paths, $session);
    $created = operation($paths, $session, 'models.create', ['apiKey' => 'author', 'kind' => 'collection', 'label' => 'Authors']);
    $models = json(operation($paths, $session, 'schema.get'), 'models');

    expect($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'reason'))->toBe('changes_pending')
        ->and($created->getStatusCode())->toBe(200)
        ->and(is_array($models) ? array_column($models, 'apiKey') : [])->toBe(['author', 'news']);
});

it('runs one apply at a time, and none while a field is converted', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One']]);
    $conversion = operation($content->paths, $content->session, 'fields.convert', ['modelId' => $content->newsModel, 'id' => $content->fields['body'], 'type' => 'text']);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $hash = reviewedHash($content->paths, $content->session);

    $converting = operation($content->paths, $content->session, 'schema.apply', ['hash' => $hash]);
    operation($content->paths, $content->session, 'jobs.cancel', ['id' => jsonText($conversion, 'job.id')]);
    $first = operation($content->paths, $content->session, 'schema.apply', ['hash' => $hash]);
    $second = operation($content->paths, $content->session, 'schema.apply', ['hash' => $hash]);

    expect(json($converting, 'reason'))->toBe('conversion_active')
        ->and($first->getStatusCode())->toBe(200)
        ->and($second->getStatusCode())->toBe(409)
        ->and(json($second, 'reason'))->toBe('apply_active');
});

it('refuses invalid input to confirm and to the history', function (): void {
    $content = ContentFixture::create();
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $checked = checkApply($content->paths, $content->session);

    $badName = operation($content->paths, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id'), 'backup' => '../config.php']);
    $unknown = operation($content->paths, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id'), 'force' => true]);
    $history = operation($content->paths, $content->session, 'schema.history', ['limit' => 0, 'before' => 'yesterday']);

    expect($badName->getStatusCode())->toBe(422)
        ->and(json($badName, 'errors'))->toBe(['backup' => 'invalid'])
        ->and(json($unknown, 'errors'))->toBe(['force' => 'unknown'])
        ->and($history->getStatusCode())->toBe(422)
        ->and(array_keys((array) json($history, 'errors')))->toBe(['limit', 'before']);
});

it('refuses options a field conversion does not take on confirm', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'body' => 'Hola']);
    $started = operation($content->paths, $content->session, 'fields.convert', ['modelId' => $content->newsModel, 'id' => $content->fields['body'], 'type' => 'text']);
    $checked = runApplyJob($content->paths, $content->session, jsonText($started, 'job.id'));

    $refused = operation($content->paths, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id'), 'backup' => 'backup-20260101-000000-abcdef.zip']);

    expect(json($checked, 'job.state'))->toBe('checked')
        ->and($refused->getStatusCode())->toBe(422)
        ->and(json($refused, 'errors'))->toBe(['backup' => 'unknown']);
});

it('reports a field made unique while records share a value', function (): void {
    $content = ContentFixture::create();
    $content->record($content->categoryModel, ['name' => 'Tech']);
    $content->record($content->categoryModel, ['name' => 'Tech']);
    editAppliedField($content->paths, 'category', 'name', 'validations', ['unique' => true]);

    $checked = checkApply($content->paths, $content->session);

    expect(json($checked, 'job.report.duplicates'))->toBe([['modelId' => $content->categoryModel, 'model' => 'Categories', 'field' => 'name']]);
});

it('applies files whose baseline is unknown as they are, and says so in the history', function (): void {
    $content = ContentFixture::create();
    $connection = testContainer($content->paths)->connection();
    $connection->execute('DELETE FROM ' . $connection->table('schema_snapshot'));
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);

    $status = operation($content->paths, $content->session, 'schema.status');
    $done = applyNow($content->paths, $content->session);
    $history = operation($content->paths, $content->session, 'schema.history');

    expect(json($status, 'baseline'))->toBe('unknown')
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json($history, 'applications.0.summary.baseline'))->toBe('unknown')
        ->and(json($history, 'applications.0.summary.changes'))->toBe([])
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'baseline'))->toBe('known');
});

/**
 * Confirms a checked apply with `$options` and runs it to the end.
 *
 * @param  array<string, mixed>  $options
 * @return array{0: Response, 1: Response}  the confirmation and the last run
 */
function confirmApply(Paths $paths, string $credentials, string $id, array $options): array
{
    $confirmed = operation($paths, $credentials, 'jobs.confirm', ['id' => $id] + $options);

    return [$confirmed, runApplyJob($paths, $credentials, $id)];
}

it('lets a developer apply in production, making the backup as part of applying', function (): void {
    $content = ContentFixture::create();
    $content->record($content->categoryModel, ['name' => 'Tech']);
    createUser($content->paths, Role::Developer, 'dev@example.com');
    $developer = signIn($content->paths, 'dev@example.com');
    setApplyConfig($content->paths, Environment::Production, SchemaEditing::Locked);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);

    $checked = checkApply($content->paths, $developer);
    [$confirmed, $done] = confirmApply($content->paths, $developer, jsonText($checked, 'job.id'), ['backup' => true]);
    $list = operation($content->paths, $content->session, 'backups.list');
    $backups = json($list, 'backups');
    $file = json($done, 'job.report.backup');

    expect(json($confirmed, 'job.state'))->toBe('converting')
        ->and(json($confirmed, 'job.report.stage'))->toBe('backup')
        ->and(json($done, 'job.state'))->toBe('done')
        ->and($file)->toBeString()
        ->and(is_array($backups) ? array_column($backups, 'file') : [])->toBe([$file])
        ->and(json($list, 'backups.0.media'))->toBeFalse()
        // Listed as made before applying the one change, and verified before it was applied.
        ->and(json($list, 'backups.0.reason'))->toBe(['kind' => 'schema', 'changes' => 1])
        ->and(json($list, 'backups.0.verification.valid'))->toBeTrue()
        ->and(json($list, 'job'))->toBeNull()
        ->and(json($done, 'job.report.verifyProgress.processed'))->toBeGreaterThan(0)
        ->and(json(operation($content->paths, $developer, 'schema.history'), 'applications.0'))->toMatchArray(['backup' => $file, 'environment' => 'production'])
        ->and(json(operation($content->paths, $developer, 'schema.status'), 'inSync'))->toBeTrue()
        ->and(operation($content->paths, $developer, 'backups.list')->getStatusCode())->toBe(403);
});

it('applies in production with an API token that only manages the schema', function (): void {
    $content = ContentFixture::create();
    $token = jsonText(operation($content->paths, $content->session, 'tokens.create', ['name' => 'Deploy', 'role' => 'developer', 'destructive' => 'always']), 'secret');
    setApplyConfig($content->paths, Environment::Production, SchemaEditing::Locked);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);

    $checked = checkApply($content->paths, $token);
    $without = operation($content->paths, $token, 'jobs.confirm', ['id' => jsonText($checked, 'job.id')]);
    [, $done] = confirmApply($content->paths, $token, jsonText($checked, 'job.id'), ['backup' => true]);

    expect(json($without, 'reason'))->toBe('backup_required')
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json(operation($content->paths, $token, 'schema.history'), 'applications.0.actor'))->toMatchArray(['type' => 'token', 'name' => 'Deploy']);
});

it('fails without applying anything when the backup made for it does not finish', function (): void {
    $content = ContentFixture::create();
    setApplyConfig($content->paths, Environment::Staging);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $checked = checkApply($content->paths, $content->session);
    $id = jsonText($checked, 'job.id');

    $confirmed = operation($content->paths, $content->session, 'jobs.confirm', ['id' => $id, 'backup' => true]);
    $backupJob = jsonText(operation($content->paths, $content->session, 'backups.list'), 'job.id');
    // An admin cancels the backup before it finishes: the apply cannot go on without it.
    operation($content->paths, $content->session, 'backups.cancel', ['id' => $backupJob]);
    $failed = runApplyJob($content->paths, $content->session, $id);

    expect(json($confirmed, 'job.report.stage'))->toBe('backup')
        ->and(json($failed, 'job.state'))->toBe('failed')
        ->and(json($failed, 'job.error'))->toBe('backup_failed')
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeFalse()
        ->and(json(operation($content->paths, $content->session, 'schema.history'), 'applications'))->toBe([])
        ->and(json(operation($content->paths, $content->session, 'backups.list'), 'job'))->toBeNull()
        ->and(json(operation($content->paths, $content->session, 'backups.list'), 'backups'))->toBe([]);
});

/**
 * Confirms an apply with `backup: true` and runs it until its backup is
 * made (`stage: verify`), and with `$started` one batch more, which starts
 * the backup's verification; returns the backup's name.
 */
function applyUntilVerifying(Paths $paths, string $credentials, string $id, bool $started = true): string
{
    operation($paths, $credentials, 'jobs.confirm', ['id' => $id, 'backup' => true]);

    for ($run = 0; $run < 50; $run++) {
        $response = operation($paths, $credentials, 'jobs.run', ['id' => $id]);

        if (json($response, 'job.report.stage') === 'verify') {
            if ($started) {
                operation($paths, $credentials, 'jobs.run', ['id' => $id]);
            }

            return jsonText($response, 'job.report.backup');
        }
    }

    throw new LogicException('The backup was not made.');
}

/**
 * Runs the unfinished backup or verification job of `backups.list` to its end.
 */
function finishBackupJob(Paths $paths, string $credentials): void
{
    $job = json(operation($paths, $credentials, 'backups.list'), 'job');
    $id = is_array($job) && is_string($job['id'] ?? null) ? $job['id'] : throw new LogicException('No backup job runs.');

    for ($run = 0; $run < 50; $run++) {
        if (json(operation($paths, $credentials, 'backups.run', ['id' => $id]), 'job.state') !== 'converting') {
            return;
        }
    }

    throw new LogicException('The backup job did not end.');
}

/**
 * Removes a backup's archive and summary from the disk, as a person with FTP access could.
 */
function removeBackupFiles(Paths $paths, string $file): void
{
    unlink($paths->storage('backups/' . $file));
    unlink($paths->storage('backups/' . $file . '.json'));
}

it('verifies the backup made for it, and applies nothing when it is damaged', function (): void {
    $content = ContentFixture::create();
    setApplyConfig($content->paths, Environment::Staging);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $id = jsonText(checkApply($content->paths, $content->session), 'job.id');
    $file = applyUntilVerifying($content->paths, $content->session, $id);
    // A byte of the archived schema changes before it is verified.
    $path = $content->paths->storage('backups/' . $file);
    file_put_contents($path, str_replace('"Topics"', '"Topicz"', (string) file_get_contents($path)));
    $failed = runApplyJob($content->paths, $content->session, $id);
    $list = operation($content->paths, $content->session, 'backups.list');

    expect(json($failed, 'job.state'))->toBe('failed')
        ->and(json($failed, 'job.error'))->toBe('backup_damaged')
        ->and(json($list, 'backups.0.verification.valid'))->toBeFalse()
        ->and(json($list, 'job'))->toBeNull()
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeFalse()
        ->and(json(operation($content->paths, $content->session, 'schema.history'), 'applications'))->toBe([]);
});

it('fails without applying anything when the verification of its backup is cancelled', function (): void {
    $content = ContentFixture::create();
    setApplyConfig($content->paths, Environment::Production);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $id = jsonText(checkApply($content->paths, $content->session), 'job.id');
    $file = applyUntilVerifying($content->paths, $content->session, $id);
    $verification = operation($content->paths, $content->session, 'backups.list');
    operation($content->paths, $content->session, 'backups.cancel', ['id' => jsonText($verification, 'job.id')]);
    $failed = runApplyJob($content->paths, $content->session, $id);

    expect(json($verification, 'job.kind'))->toBe('backups.verify')
        ->and(json($verification, 'job.report.file'))->toBe($file)
        ->and(json($failed, 'job.state'))->toBe('failed')
        ->and(json($failed, 'job.error'))->toBe('backup_failed')
        ->and(json(operation($content->paths, $content->session, 'schema.history'), 'applications'))->toBe([])
        // The backup stays, unverified.
        ->and(json(operation($content->paths, $content->session, 'backups.list'), 'backups.0'))->toMatchArray(['file' => $file, 'verification' => null]);
});

it('fails without applying anything when the backup made for it is gone before its verification starts', function (): void {
    $content = ContentFixture::create();
    setApplyConfig($content->paths, Environment::Staging);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $id = jsonText(checkApply($content->paths, $content->session), 'job.id');
    removeBackupFiles($content->paths, applyUntilVerifying($content->paths, $content->session, $id, started: false));
    $failed = runApplyJob($content->paths, $content->session, $id);

    expect(json($failed, 'job.state'))->toBe('failed')
        ->and(json($failed, 'job.error'))->toBe('backup_failed')
        ->and(json(operation($content->paths, $content->session, 'backups.list'), 'job'))->toBeNull()
        ->and(json(operation($content->paths, $content->session, 'schema.history'), 'applications'))->toBe([]);
});

it('fails without applying anything when the verification of its backup cannot go on', function (): void {
    $content = ContentFixture::create();
    setApplyConfig($content->paths, Environment::Staging);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $id = jsonText(checkApply($content->paths, $content->session), 'job.id');
    $file = applyUntilVerifying($content->paths, $content->session, $id);
    $verification = jsonText(operation($content->paths, $content->session, 'backups.list'), 'job.id');
    // The backup disappears while it is verified: the verification's batch fails.
    removeBackupFiles($content->paths, $file);
    $failed = runApplyJob($content->paths, $content->session, $id);
    $verified = testContainer($content->paths)->jobs()->find($verification);

    expect(json($failed, 'job.state'))->toBe('failed')
        ->and(json($failed, 'job.error'))->toBe('backup_failed')
        ->and($verified?->state->value)->toBe('failed')
        ->and($verified?->error)->toBe('not_found')
        ->and(json(operation($content->paths, $content->session, 'schema.history'), 'applications'))->toBe([]);
});

it('waits to verify its backup while another backup runs, then applies', function (): void {
    $content = ContentFixture::create();
    setApplyConfig($content->paths, Environment::Production);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $id = jsonText(checkApply($content->paths, $content->session), 'job.id');
    $file = applyUntilVerifying($content->paths, $content->session, $id, started: false);
    // An admin starts a backup in Settings › Backups before the verification could.
    $manual = operation($content->paths, $content->session, 'backups.create');
    $waiting = operation($content->paths, $content->session, 'jobs.run', ['id' => $id]);
    $stillWaiting = operation($content->paths, $content->session, 'jobs.run', ['id' => $id]);
    finishBackupJob($content->paths, $content->session);
    $done = runApplyJob($content->paths, $content->session, $id);
    $list = operation($content->paths, $content->session, 'backups.list');
    $backups = json($list, 'backups');
    $verified = [];

    foreach (is_array($backups) ? $backups : [] as $backup) {
        if (is_array($backup) && is_string($backup['file'] ?? null)) {
            $verified[$backup['file']] = is_array($backup['verification'] ?? null) ? $backup['verification']['valid'] ?? null : null;
        }
    }

    expect($manual->getStatusCode())->toBe(200)
        ->and(json($waiting, 'job'))->toMatchArray(['state' => 'converting', 'error' => null])
        ->and(json($waiting, 'job.report.stage'))->toBe('verify')
        ->and(json($stillWaiting, 'job.report.stage'))->toBe('verify')
        ->and(json($done, 'job.state'))->toBe('done')
        ->and($verified[$file] ?? null)->toBeTrue()
        ->and($verified)->toHaveCount(2)
        ->and(json(operation($content->paths, $content->session, 'schema.history'), 'applications.0.backup'))->toBe($file);
});

it('goes on when Settings › Backups finished verifying its backup first', function (): void {
    $content = ContentFixture::create();
    setApplyConfig($content->paths, Environment::Staging);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $id = jsonText(checkApply($content->paths, $content->session), 'job.id');
    $file = applyUntilVerifying($content->paths, $content->session, $id);
    // An admin's open Backups page runs the verification to its end.
    finishBackupJob($content->paths, $content->session);
    $done = runApplyJob($content->paths, $content->session, $id);

    expect(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.backup'))->toBe($file)
        ->and(json(operation($content->paths, $content->session, 'backups.list'), 'backups.0.verification.valid'))->toBeTrue()
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeTrue();
});

it('refuses to make a backup for the apply while another backup runs', function (): void {
    $content = ContentFixture::create();
    setApplyConfig($content->paths, Environment::Production);
    editAppliedFile($content->paths, 'models/category.json', static fn(array $data): array => ['label' => 'Topics'] + $data);
    $checked = checkApply($content->paths, $content->session);
    operation($content->paths, $content->session, 'backups.create');

    $refused = operation($content->paths, $content->session, 'jobs.confirm', ['id' => jsonText($checked, 'job.id'), 'backup' => true]);

    expect($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'reason'))->toBe('backup_running')
        ->and(json(operation($content->paths, $content->session, 'jobs.get', ['id' => jsonText($checked, 'job.id')]), 'job.state'))->toBe('checked');
});
