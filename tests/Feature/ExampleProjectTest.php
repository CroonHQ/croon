<?php

declare(strict_types=1);

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\Environment;
use Croon\Config\SchemaEditing;
use Croon\Paths;
use Croon\Tests\Support\TemporaryInstallation;
use Symfony\Component\HttpFoundation\Response;

const EXAMPLE_LANGUAGES = ['ca', 'es', 'fr', 'de', 'it', 'pt'];

/**
 * A new installation made with the example project, signed in as the
 * administrator the installer created.
 *
 * @return array{paths: Paths, session: string}
 */
function installedExample(Environment $environment = Environment::Development): array
{
    $paths = TemporaryInstallation::create();
    $installed = exampleInstall($paths, ['environment' => $environment->value, 'schemaEditing' => 'open']);

    if ($installed->getStatusCode() !== 201) {
        throw new LogicException('The example was not installed: ' . $installed->getContent());
    }

    return ['paths' => $paths, 'session' => signIn($paths)];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function exampleInstall(Paths $paths, array $overrides = []): Response
{
    return request('POST', '/api/install', $paths->root, json: json_encode($overrides + [
        'environment' => 'development',
        'database' => ['driver' => 'sqlite'],
        'admin' => ['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'password' => TEST_PASSWORD],
        'example' => true,
    ], JSON_THROW_ON_ERROR));
}

function exampleConfig(Paths $paths, Environment $environment, SchemaEditing $editing = SchemaEditing::Open): void
{
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $environment, $editing, $config->secret, $config->database));
}

/**
 * Calls `example.remove` until it is done and returns what the calls did
 * together.
 *
 * @param  array<string, mixed>  $input
 * @return array{deleted: int, models: int, deletedAssets: int, calls: int}
 */
function removeExample(Paths $paths, string $session, array $input = []): array
{
    $total = ['deleted' => 0, 'models' => 0, 'deletedAssets' => 0, 'calls' => 0];

    do {
        $response = operation($paths, $session, 'example.remove', $input);

        if ($response->getStatusCode() !== 200) {
            throw new LogicException('example.remove failed: ' . $response->getContent());
        }

        foreach (['deleted', 'models', 'deletedAssets'] as $key) {
            $count = json($response, $key);
            $total[$key] += is_int($count) ? $count : 0;
        }

        $total['calls']++;
    } while (json($response, 'done') !== true);

    return $total;
}

/**
 * The rows at a dot path of a response: its items that are objects.
 *
 * @return list<array<mixed>>
 */
function exampleRows(Response $response, string $path): array
{
    $rows = json($response, $path);

    return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
}

/**
 * The distinct values of a column of rows, as text.
 *
 * @param  list<array<mixed>>  $rows
 * @return list<string>
 */
function exampleColumn(array $rows, string $column): array
{
    return array_values(array_unique(array_map(static fn(mixed $value): string => (string) json_encode($value), array_column($rows, $column))));
}

/**
 * The files under a folder of an installation, as paths relative to it.
 *
 * @return list<string>
 */
function exampleFiles(string $folder): array
{
    if (! is_dir($folder)) {
        return [];
    }

    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->isFile()) {
            $files[] = substr($file->getPathname(), strlen($folder) + 1);
        }
    }

    sort($files);

    return $files;
}

it('says in the installer status whether this installation can take the example', function (): void {
    $writable = TemporaryInstallation::create();
    $readOnly = TemporaryInstallation::create();
    $withSchema = TemporaryInstallation::create();
    mkdir($readOnly->media(), 0o555);
    mkdir($withSchema->schema('models'), recursive: true);
    file_put_contents($withSchema->schema('models/news.json'), '{}');

    expect(json(request('GET', '/api/install', $writable->root), 'example'))->toBeTrue()
        ->and(json(request('GET', '/api/install', $readOnly->root), 'example'))->toBeFalse()
        // Models uploaded with the code are the project's: the example would replace them.
        ->and(json(request('GET', '/api/install', $withSchema->root), 'example'))->toBeFalse()
        ->and(json(exampleInstall($withSchema), 'errors.example'))->toBe('unavailable')
        ->and(is_file($withSchema->schema('models/news.json')))->toBeTrue();

    chmod($readOnly->media(), 0o755);
});

it('names the one reason the example cannot be added, and counts a project already in schema/', function (): void {
    $writable = TemporaryInstallation::create();
    $readOnly = TemporaryInstallation::create();
    $withSchema = TemporaryInstallation::create();
    mkdir($readOnly->media(), 0o555);
    mkdir($withSchema->schema('models'), recursive: true);
    mkdir($withSchema->schema('seeders/page'), recursive: true);
    mkdir($withSchema->schema('seeders/assets/abc'), recursive: true);
    file_put_contents($withSchema->schema('models/page.json'), '{}');
    file_put_contents($withSchema->schema('models/post.json'), '{}');
    file_put_contents($withSchema->schema('seeders/page/one.json'), '{}');
    file_put_contents($withSchema->schema('seeders/assets/abc/photo.json'), '{}');

    $empty = request('GET', '/api/install', $writable->root);
    $unwritable = request('GET', '/api/install', $readOnly->root);
    $project = request('GET', '/api/install', $withSchema->root);
    chmod($readOnly->media(), 0o755);

    expect(json($empty, 'exampleUnavailable'))->toBeNull()
        ->and(json($empty, 'project'))->toBeNull()
        ->and(json($unwritable, 'exampleUnavailable'))->toBe('media_not_writable')
        ->and(json($project, 'exampleUnavailable'))->toBe('schema_has_project')
        ->and(json($project, 'project.models'))->toBe(2)
        ->and(json($project, 'project.records'))->toBe(1);
});

it('does not install while schema/ holds a project and a package waits, whatever the install asks for', function (): void {
    $paths = TemporaryInstallation::create();
    mkdir($paths->schema('models'), recursive: true);
    file_put_contents($paths->schema('models/page.json'), '{}');
    mkdir($paths->storage('packages'), recursive: true);
    file_put_contents($paths->storage('packages/site.zip'), 'zip');

    $status = request('GET', '/api/install', $paths->root);
    $refused = exampleInstall($paths, ['example' => false]);

    expect(json($status, 'packageCount'))->toBe(1)
        ->and(json($status, 'project.models'))->toBe(1)
        ->and($refused->getStatusCode())->toBe(422)
        ->and(json($refused, 'errors.schema'))->toBe('project_and_package')
        ->and(is_file($paths->config()))->toBeFalse();

    unlink($paths->storage('packages/site.zip'));

    // Without the package, the project's files stay and nothing is applied.
    expect(exampleInstall($paths, ['example' => false])->getStatusCode())->toBe(201)
        ->and(is_file($paths->schema('models/page.json')))->toBeTrue();
});

it('installs the example project: its models, its records as samples in two languages, and its images drawn', function (): void {
    ['paths' => $paths, 'session' => $session] = installedExample();
    $schema = operation($paths, $session, 'schema.get');
    $locales = [jsonText($schema, 'locales.0.code'), jsonText($schema, 'locales.1.code')];
    $samples = exampleRows(operation($paths, $session, 'samples.list'), 'models');
    $models = array_column(exampleRows($schema, 'models'), 'kind', 'apiKey');
    $assets = operation($paths, $session, 'assets.list', ['limit' => 100]);
    $projects = request('GET', '/api/content/project?locale=' . $locales[1], $paths->root);
    $home = request('GET', '/api/content/page?filter[slug]=home&locale=' . $locales[1], $paths->root);

    ksort($models);

    expect(json($schema, 'locales'))->toHaveCount(2)
        ->and($locales[0])->toBe('en')
        ->and($locales[1])->toBeIn(EXAMPLE_LANGUAGES)
        ->and($models)->toBe([
            'client' => 'collection', 'galleryBlock' => 'block', 'hero' => 'block', 'page' => 'collection', 'post' => 'collection', 'project' => 'collection',
            'quote' => 'block', 'service' => 'collection', 'siteSettings' => 'singleton', 'teamMember' => 'collection', 'textBlock' => 'block',
        ])
        ->and(json(operation($paths, $session, 'schema.status'), 'inSync'))->toBeTrue()
        ->and(json(operation($paths, $session, 'schema.history'), 'applications.0.summary.origin'))->toBe('example')
        // Every record is a sample, and so is every file.
        ->and(array_sum(array_column($samples, 'samples')))->toBe(21)
        ->and(array_sum(array_column($samples, 'published')))->toBe(18)
        ->and(json(operation($paths, $session, 'samples.list'), 'assets'))->toBe(13)
        ->and(exampleRows($assets, 'assets'))->toHaveCount(13)
        ->and(exampleColumn(exampleRows($assets, 'assets'), 'sample'))->toBe(['true'])
        ->and(exampleColumn(exampleRows($assets, 'assets'), 'mime'))->toBe(['"image\/png"'])
        ->and(array_keys((array) json($assets, 'assets.0.alt')))->toBe($locales)
        // Sites read the published ones, translated, with their images and blocks.
        ->and(exampleRows($projects, 'data'))->toHaveCount(3)
        ->and(array_column(exampleRows($projects, 'data'), 'title'))->not->toContain('A new identity for Harbour Bakery')
        ->and(json($projects, 'data.0.cover.url'))->toBeString()
        ->and(array_column(exampleRows($home, 'data.0.sections'), 'type'))->toBe(['hero', 'textBlock', 'galleryBlock', 'quote'])
        ->and(json(operation($paths, $session, 'project.settings.get'), 'settings.dashboardNote'))->toContain('example project');
});

it('plans the publication of one record a week after the installation, and writes one in English only', function (): void {
    ['paths' => $paths, 'session' => $session] = installedExample();
    $scheduled = operation($paths, $session, 'records.scheduled');
    $at = new DateTimeImmutable(jsonText($scheduled, 'schedules.0.at'));
    $models = array_column(exampleRows(operation($paths, $session, 'schema.get'), 'models'), 'id', 'apiKey');
    $posts = exampleRows(operation($paths, $session, 'records.list', ['modelId' => $models['post']]), 'records');
    $english = array_values(array_filter($posts, static fn(array $record): bool => is_array($record['draft'] ?? null) && ($record['draft']['slug'] ?? null) === 'only-in-english'));

    expect(json($scheduled, 'total'))->toBe(1)
        ->and(json($scheduled, 'schedules.0.title'))->toBe('This post is scheduled')
        ->and(json($scheduled, 'schedules.0.action'))->toBe('publish')
        ->and($at->getTimestamp() - time())->toBeGreaterThan(6 * 86_400)->toBeLessThanOrEqual(7 * 86_400)
        ->and($english[0]['locales'] ?? null)->toBe(['en']);
});

it('keeps every translated text of the example in each of its languages', function (): void {
    $project = testContainer(TemporaryInstallation::create(installed: true))->exampleProject();
    $read = $project->seeders()->read();
    $codes = $project->schema()->localeCodes();
    $incomplete = [];

    foreach ($read['seeders'] as $seeder) {
        foreach ($seeder->values as $field => $value) {
            // A translated value is keyed by language; the record in English only has no others.
            if (is_array($value) && array_key_exists('en', $value) && $seeder->locales === null && array_keys($value) !== $codes) {
                $incomplete[] = "{$seeder->file}: {$field}";
            }
        }
    }

    expect($read['errors'])->toBe([])
        ->and($read['seeders'])->toHaveCount(21)
        ->and($codes)->toBe(['en', ...EXAMPLE_LANGUAGES])
        ->and($incomplete)->toBe([])
        ->and(array_diff(array_column($read['seeders'], 'modelId'), $project->modelIds()))->toBe([])
        ->and(array_unique(array_column($read['seeders'], 'sample')))->toBe([true]);
});

it('installs empty exactly as before when the example is not chosen', function (): void {
    $paths = TemporaryInstallation::create();
    $installed = exampleInstall($paths, ['example' => false]);
    $session = signIn($paths);

    expect($installed->getStatusCode())->toBe(201)
        ->and(body($installed))->toBe(['adminUrl' => '/admin/'])
        ->and(is_dir($paths->schema()))->toBeFalse()
        ->and(json(operation($paths, $session, 'schema.get'), 'models'))->toBe([])
        ->and(json(operation($paths, $session, 'example.get'), 'installed'))->toBeFalse()
        ->and(json(operation($paths, $session, 'example.remove'), 'reason'))->toBe('no_example');
});

it('refuses the example with a package, or where it cannot be drawn, and leaves nothing behind', function (): void {
    $paths = TemporaryInstallation::create();
    mkdir($paths->media(), 0o555);

    $both = exampleInstall($paths, ['package' => 'site.zip', 'packagePassword' => 'a long package password']);
    $unavailable = exampleInstall($paths);
    chmod($paths->media(), 0o755);

    expect(json($both, 'errors.example'))->toBe('invalid')
        ->and($unavailable->getStatusCode())->toBe(422)
        ->and(json($unavailable, 'errors.example'))->toBe('unavailable')
        ->and(is_file($paths->config()))->toBeFalse()
        ->and(is_dir($paths->schema()))->toBeFalse()
        // Nothing was kept, so the installation can be made again.
        ->and(exampleInstall($paths)->getStatusCode())->toBe(201);
});

it('removes the example whole and leaves the installation as one made empty', function (): void {
    ['paths' => $paths, 'session' => $session] = installedExample();
    $before = body(operation($paths, $session, 'example.get'));
    $removed = removeExample($paths, $session);
    $schema = operation($paths, $session, 'schema.get');
    $migrations = glob($paths->schema('migrations/*.json')) ?: [];
    $migration = json_decode((string) file_get_contents($migrations[0] ?? ''), true);
    $steps = is_array($migration) && is_array($migration['steps'] ?? null) ? array_values(array_filter($migration['steps'], is_array(...))) : [];

    expect($before['installed'])->toBeTrue()
        ->and($before['models'])->toHaveCount(11)
        ->and([$before['records'], $before['changed'], $before['edited'], $before['assets'], $before['blockedBy'], $before['locked'], $before['allowed']])->toBe([21, 0, 0, 13, [], false, true])
        ->and($removed)->toBe(['deleted' => 21, 'models' => 11, 'deletedAssets' => 13, 'calls' => 1])
        ->and(json($schema, 'models'))->toBe([])
        ->and(array_column((array) json($schema, 'locales'), 'code'))->toBe(['en'])
        ->and(json($schema, 'navigation.items'))->toBe([['kind' => 'media']])
        ->and(json(operation($paths, $session, 'schema.status'), 'inSync'))->toBeTrue()
        ->and(body(operation($paths, $session, 'samples.list')))->toBe(['available' => true, 'models' => [], 'linked' => 0, 'assets' => 0, 'unusedAssets' => 0])
        ->and(json(operation($paths, $session, 'assets.list'), 'assets'))->toBe([])
        ->and(json(operation($paths, $session, 'records.scheduled'), 'total'))->toBe(0)
        ->and(json(operation($paths, $session, 'project.settings.get'), 'settings.dashboardNote'))->toBe('')
        ->and(exampleFiles($paths->media()))->toBe([])
        ->and(exampleFiles($paths->schema('models')))->toBe([])
        // The models went as models do: with the migration that deletes their records elsewhere.
        ->and($migrations)->toHaveCount(1)
        ->and(exampleColumn($steps, 'kind'))->toBe(['"deleteModel"'])
        ->and($steps)->toHaveCount(11)
        ->and(json(operation($paths, $session, 'example.get'), 'installed'))->toBeFalse()
        ->and(operation($paths, $session, 'example.remove')->getStatusCode())->toBe(409);
});

it('keeps what is not of the example: other models, their languages, a note someone rewrote, and an image they use', function (): void {
    ['paths' => $paths, 'session' => $session] = installedExample();
    $locales = json(operation($paths, $session, 'schema.get'), 'locales');
    $image = jsonText(operation($paths, $session, 'assets.list', ['limit' => 1]), 'assets.0.id');
    $own = jsonText(operation($paths, $session, 'models.create', ['apiKey' => 'event', 'kind' => 'collection', 'label' => 'Events']), 'model.id');
    operation($paths, $session, 'fields.create', ['modelId' => $own, 'apiKey' => 'name', 'type' => 'text', 'label' => 'Name']);
    operation($paths, $session, 'fields.create', ['modelId' => $own, 'apiKey' => 'photo', 'type' => 'media', 'label' => 'Photo']);
    $event = jsonText(operation($paths, $session, 'records.create', ['modelId' => $own, 'values' => ['name' => 'Opening', 'photo' => $image]]), 'record.id');
    operation($paths, $session, 'project.note.update', ['note' => 'Our own note.']);

    $removed = removeExample($paths, $session);
    $schema = operation($paths, $session, 'schema.get');

    expect($removed['models'])->toBe(11)
        ->and($removed['deletedAssets'])->toBe(12)
        ->and(array_column((array) json($schema, 'models'), 'apiKey'))->toBe(['event'])
        ->and(json($schema, 'locales'))->toBe($locales)
        // The example's folders went with their models; the menu keeps the rest.
        ->and(json($schema, 'navigation.items'))->toBe([['kind' => 'media'], ['kind' => 'model', 'model' => $own]])
        ->and(json(operation($paths, $session, 'records.get', ['id' => $event]), 'record.draft.photo'))->toBe($image)
        ->and(array_column((array) json(operation($paths, $session, 'assets.list'), 'assets'), 'id'))->toBe([$image])
        ->and(json(operation($paths, $session, 'project.settings.get'), 'settings.dashboardNote'))->toBe('Our own note.')
        ->and(json(operation($paths, $session, 'schema.status'), 'inSync'))->toBeTrue();
});

it('is not removed while a model outside the example refers to one of its models', function (): void {
    ['paths' => $paths, 'session' => $session] = installedExample();
    $models = array_column((array) json(operation($paths, $session, 'schema.get'), 'models'), 'id', 'apiKey');
    $own = jsonText(operation($paths, $session, 'models.create', ['apiKey' => 'event', 'kind' => 'collection', 'label' => 'Events']), 'model.id');
    $field = jsonText(operation($paths, $session, 'fields.create', ['modelId' => $own, 'apiKey' => 'host', 'type' => 'relation', 'label' => 'Host', 'settings' => ['models' => [$models['teamMember']]]]), 'field.id');
    $blocked = [['modelId' => $own, 'model' => 'Events', 'field' => 'Host']];

    $refused = operation($paths, $session, 'example.remove');

    expect(json(operation($paths, $session, 'example.get'), 'blockedBy'))->toBe($blocked)
        ->and($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'reason'))->toBe('in_use')
        ->and(json($refused, 'fields'))->toBe($blocked)
        ->and(json(operation($paths, $session, 'example.get'), 'records'))->toBe(21);

    operation($paths, $session, 'fields.delete', ['modelId' => $own, 'id' => $field]);

    expect(removeExample($paths, $session)['models'])->toBe(11);
});

it('asks for the project\'s name before deleting records that are no longer samples', function (): void {
    ['paths' => $paths, 'session' => $session] = installedExample(Environment::Staging);
    $models = array_column((array) json(operation($paths, $session, 'schema.get'), 'models'), 'id', 'apiKey');
    $client = jsonText(operation($paths, $session, 'records.list', ['modelId' => $models['client']]), 'records.0.id');
    // Outside development, a sample someone changes is theirs, and so is a record they add.
    operation($paths, $session, 'records.update', ['id' => $client, 'version' => versionOf($paths, $client), 'values' => ['website' => 'https://example.com/ours']]);
    operation($paths, $session, 'records.create', ['modelId' => $models['client'], 'values' => ['name' => 'Our own client']]);
    operation($paths, $session, 'project.settings.update', ['name' => 'Studio']);

    $missing = operation($paths, $session, 'example.remove');
    $wrong = operation($paths, $session, 'example.remove', ['confirm' => 'studio']);

    expect(json(operation($paths, $session, 'example.get'), 'changed'))->toBe(2)
        ->and(json(operation($paths, $session, 'example.get'), 'records'))->toBe(22)
        ->and($missing->getStatusCode())->toBe(422)
        ->and(json($missing, 'errors.confirm'))->toBe('required')
        ->and(json($wrong, 'errors.confirm'))->toBe('mismatch')
        ->and(json(operation($paths, $session, 'example.get'), 'records'))->toBe(22)
        ->and(removeExample($paths, $session, ['confirm' => 'Studio']))->toBe(['deleted' => 22, 'models' => 11, 'deletedAssets' => 13, 'calls' => 1]);
});

it('asks for the project\'s name too when someone else edited a sample in development, and keeps an image they made theirs', function (): void {
    ['paths' => $paths, 'session' => $session] = installedExample();
    createUser($paths, 'developer', 'grace@example.com');
    $developer = signIn($paths, 'grace@example.com');
    $models = array_column(exampleRows(operation($paths, $session, 'schema.get'), 'models'), 'id', 'apiKey');
    $client = jsonText(operation($paths, $session, 'records.list', ['modelId' => $models['client']]), 'records.0.id');
    $image = jsonText(operation($paths, $session, 'assets.list', ['limit' => 1]), 'assets.0.id');
    operation($paths, $developer, 'records.update', ['id' => $client, 'version' => versionOf($paths, $client), 'values' => ['website' => 'https://example.com/ours']]);
    // An example image that is no longer a sample file is someone's own.
    testContainer($paths)->assets()->markSample($image, false);

    $status = operation($paths, $session, 'example.get');
    $missing = operation($paths, $session, 'example.remove');
    $removed = removeExample($paths, $session, ['confirm' => 'Croon']);

    expect([json($status, 'changed'), json($status, 'edited')])->toBe([0, 1])
        ->and(json($missing, 'errors.confirm'))->toBe('required')
        ->and($removed['deletedAssets'])->toBe(12)
        ->and(array_column(exampleRows(operation($paths, $session, 'assets.list'), 'assets'), 'id'))->toBe([$image]);
});

it('undoes the example whole when the installation fails, files included', function (): void {
    $paths = TemporaryInstallation::create();
    // A folder where config.php goes makes its write fail, after the example was added.
    mkdir($paths->config());
    // The failed write warns and the failure is logged; neither is this test's output.
    $log = ini_set('error_log', '/dev/null');
    set_error_handler(static fn(): bool => true, E_WARNING);

    try {
        $failed = exampleInstall($paths);
    } finally {
        restore_error_handler();
        ini_set('error_log', (string) $log);
        rmdir($paths->config());
    }

    expect($failed->getStatusCode())->toBe(500)
        ->and(exampleFiles($paths->schema()))->toBe(['.htaccess'])
        ->and(exampleFiles($paths->media()))->toBe([])
        ->and(exampleInstall($paths)->getStatusCode())->toBe(201);
});

it('keeps the IDs of its models from one release to the next', function (): void {
    $ids = testContainer(TemporaryInstallation::create(installed: true))->exampleProject()->modelIds();
    sort($ids);

    // An installation has the example while its schema holds one of these: changing one orphans those models.
    expect($ids)->toBe([
        'm_0ogobazqipdc', 'm_31lkhwft9tjz', 'm_9x1lfuqvcsu0', 'm_ats2mijraaqk', 'm_bx6op8hadli2', 'm_fgstin5crc72',
        'm_fzd7dxz1u13e', 'm_o06o3kbr6lhj', 'm_oqgz1ak4yayf', 'm_snyjfxvvt12o', 'm_ukxhxzdmmxvn',
    ]);
});

it('is removed only where schema editing is open, by someone who manages the schema, all content, and media', function (): void {
    ['paths' => $paths, 'session' => $session] = installedExample();
    $role = jsonText(operation($paths, $session, 'roles.create', ['name' => 'Builder', 'permissions' => ['schema.manage', 'content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    createUser($paths, $role, 'grace@example.com');
    $builder = signIn($paths, 'grace@example.com');
    createUser($paths, 'editor', 'edith@example.com');
    $editor = signIn($paths, 'edith@example.com');

    $withoutMedia = operation($paths, $builder, 'example.remove');
    $withoutSchema = operation($paths, $editor, 'example.remove');
    exampleConfig($paths, Environment::Production, SchemaEditing::Locked);
    $locked = operation($paths, $session, 'example.remove');

    expect([$withoutMedia->getStatusCode(), json($withoutMedia, 'reason')])->toBe([403, 'forbidden'])
        ->and([$withoutSchema->getStatusCode(), json($withoutSchema, 'reason')])->toBe([403, 'forbidden'])
        ->and(operation($paths, $editor, 'example.get')->getStatusCode())->toBe(403)
        ->and(json(operation($paths, $builder, 'example.get'), 'assets'))->toBe(0)
        ->and(json(operation($paths, $builder, 'example.get'), 'allowed'))->toBeFalse()
        ->and([$locked->getStatusCode(), json($locked, 'reason')])->toBe([403, 'schema_locked'])
        ->and(json(operation($paths, $session, 'example.get'), 'locked'))->toBeTrue()
        ->and(json(operation($paths, $session, 'example.get'), 'records'))->toBe(21);

    exampleConfig($paths, Environment::Production);

    // Samples left where the content is real are removed there too.
    expect(removeExample($paths, $session)['models'])->toBe(11);
});

it('deletes the records a batch at a time until none is left', function (): void {
    ['paths' => $paths, 'session' => $session] = installedExample();
    $models = array_column((array) json(operation($paths, $session, 'schema.get'), 'models'), 'id', 'apiKey');

    for ($index = 0; $index < 100; $index++) {
        operation($paths, $session, 'records.create', ['modelId' => $models['client'], 'values' => ['name' => "Client {$index}"], 'sample' => true]);
    }

    $first = body(operation($paths, $session, 'example.remove'));
    $rest = removeExample($paths, $session);

    expect($first)->toBe(['deleted' => 100, 'remaining' => 21, 'models' => 0, 'deletedAssets' => 0, 'done' => false])
        ->and($rest)->toBe(['deleted' => 21, 'models' => 11, 'deletedAssets' => 13, 'calls' => 1]);
});

it('holds an agent outside development until the person it works for confirms', function (): void {
    ['paths' => $paths, 'session' => $session] = installedExample(Environment::Staging);
    $token = jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Agent', 'role' => 'admin']), 'secret');

    $held = operation($paths, $token, 'example.remove');

    expect($held->getStatusCode())->toBe(403)
        ->and(json($held, 'reason'))->toBe('confirmation_unavailable')
        ->and(json(operation($paths, $session, 'example.get'), 'records'))->toBe(21);
});
