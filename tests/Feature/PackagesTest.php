<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Auth\Authenticator;
use Croon\Auth\DestructiveCalls;
use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\Environment;
use Croon\Config\UpdateConfig;
use Croon\Container;
use Croon\Jobs\FieldConversionJob;
use Croon\Jobs\JobState;
use Croon\Packages\Package;
use Croon\Packages\PackageManifest;
use Croon\Packages\PasswordBox;
use Croon\Packages\ProjectSettingsPart;
use Croon\Paths;
use Croon\Support\SystemClock;
use Croon\Sync\SyncSettings;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\FakeHttp;
use Croon\Tests\Support\FakeRelease;
use Croon\Tests\Support\FormsPackage;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Croon\Webhooks\PayloadFormat;
use Croon\Webhooks\Webhook;
use Croon\Webhooks\WebhookEvent;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const PACKAGE_PASSWORD = 'a long package password';

/**
 * The job an operation answered with.
 *
 * @return array<mixed>
 */
function packageJob(Response $response): array
{
    $job = json($response, 'job');

    return is_array($job) ? $job : throw new LogicException('No job: ' . $response->getContent());
}

/**
 * The value at a dot path of a job, or of other decoded JSON, such as
 * `report.preview.parts`.
 */
function packageAt(mixed $job, string $path): mixed
{
    $value = $job;

    foreach (explode('.', $path) as $segment) {
        if (! is_array($value) || ! array_key_exists($segment, $value)) {
            return null;
        }

        $value = $value[$segment];
    }

    return $value;
}

/**
 * Runs a package job with `packages.run` while it runs without an error.
 *
 * @param  array<mixed>  $job
 * @return array<mixed>
 */
function packageRun(Paths $paths, string $session, array $job): array
{
    for ($batch = 0; in_array(packageAt($job, 'state'), ['checking', 'converting'], true) && packageAt($job, 'error') === null; $batch++) {
        if ($batch > 500) {
            throw new LogicException('The job did not stop running.');
        }

        $job = packageJob(operation($paths, $session, 'packages.run', ['id' => packageAt($job, 'id')]));
    }

    return $job;
}

/**
 * Text at a dot path of a job, failing the test when the path holds anything else.
 */
function packageText(mixed $job, string $path): string
{
    $value = packageAt($job, $path);

    return is_string($value) ? $value : throw new LogicException("No text at {$path}.");
}

/**
 * Exports a package and returns its file name.
 *
 * @param  array<string, mixed>  $input
 */
function packageExport(Paths $paths, string $session, array $input): string
{
    // A complete package needs a password; the release it may carry is tested on its own.
    $input = ($input['type'] ?? null) === 'complete' ? ['password' => PACKAGE_PASSWORD, 'release' => false, ...$input] : $input;
    $job = packageRun($paths, $session, packageJob(operation($paths, $session, 'packages.create', $input)));
    $file = packageAt($job, 'report.package.file');

    return packageAt($job, 'state') === 'done' && is_string($file) ? $file : throw new LogicException('The export did not finish: ' . json_encode($job));
}

/**
 * The entries of a package, read with PHP's own `ZipArchive`.
 *
 * @return array<string, string>
 */
function packageEntries(Paths $paths, string $file): array
{
    $zip = new ZipArchive();
    expect($zip->open($paths->storage('packages/' . $file), ZipArchive::CHECKCONS))->toBeTrue();
    $entries = [];

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $entries[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
    }

    $zip->close();

    return $entries;
}

/**
 * The decoded lines of a JSON Lines entry.
 *
 * @param  array<string, string>  $entries
 * @return list<array<mixed>>
 */
function packageLines(array $entries, string $path): array
{
    return array_map(
        static fn(string $line): array => (array) json_decode($line, true, 64, JSON_THROW_ON_ERROR),
        array_values(array_filter(explode("\n", $entries[$path] ?? ''))),
    );
}

/**
 * @param  array<mixed>  $entries
 * @return array<mixed>
 */
function packageManifest(array $entries): array
{
    $manifest = $entries['manifest.json'] ?? null;

    return (array) json_decode(is_string($manifest) ? $manifest : '', true, 64, JSON_THROW_ON_ERROR);
}

/**
 * Puts a package of one installation among another's, as an upload does.
 */
function packageCopy(Paths $from, Paths $to, string $file): void
{
    if (! is_dir($to->storage('packages'))) {
        mkdir($to->storage('packages'), recursive: true);
    }

    copy($from->storage('packages/' . $file), $to->storage('packages/' . $file));
    copy($from->storage('packages/' . $file . '.json'), $to->storage('packages/' . $file . '.json'));
}

/**
 * Writes a package again with `$change` applied to its entries, every
 * entry stored, as Croon writes them.
 *
 * @param  callable(array<string, string>): array<mixed>  $change
 */
function packageRewrite(Paths $paths, string $file, callable $change): void
{
    $entries = array_map(static fn(mixed $contents): string => is_string($contents) ? $contents : '', $change(packageEntries($paths, $file)));
    $path = $paths->storage('packages/' . $file);
    unlink($path);
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE);

    foreach ($entries as $name => $contents) {
        $zip->addFromString((string) $name, $contents);
        $zip->setCompressionName((string) $name, ZipArchive::CM_STORE);
    }

    $zip->close();
}

/**
 * Inspects a package and runs the inspection to its end.
 *
 * @return array<mixed>
 */
function packageInspect(Paths $paths, string $session, string $file): array
{
    return packageRun($paths, $session, packageJob(operation($paths, $session, 'packages.inspect', ['file' => $file])));
}

/**
 * Confirms an inspected import: `packages.import`'s answer.
 *
 * @param  array<mixed>  $inspected
 * @param  array<string, mixed>  $input
 */
function packageConfirm(Paths $paths, string $session, array $inspected, array $input = []): Response
{
    return operation($paths, $session, 'packages.import', ['id' => packageAt($inspected, 'id')] + $input);
}

/**
 * Confirms an inspected import and runs it, failing the test when it is refused.
 *
 * @param  array<mixed>  $inspected
 * @param  array<string, mixed>  $input
 * @return array<mixed>
 */
function packageImport(Paths $paths, string $session, array $inspected, array $input = []): array
{
    $confirmed = packageConfirm($paths, $session, $inspected, $input);

    return $confirmed->getStatusCode() === 200 ? packageRun($paths, $session, packageJob($confirmed)) : throw new LogicException('The import was refused: ' . $confirmed->getContent());
}

/**
 * The status and reason of a refused answer.
 *
 * @return array{int, mixed}
 */
function packageRefusal(Response $response): array
{
    return [$response->getStatusCode(), json($response, 'reason')];
}

/**
 * A development installation with content, a logo, and an image filed in
 * a folder, and a copy of it as it was then: another installation of the
 * same project, with the same schema applied and the same admin.
 *
 * @return array{ContentFixture, Paths, array{shared: string, category: string, photo: string, folder: string, cover: string}}
 */
function packageInstallations(): array
{
    $content = ContentFixture::create();
    $paths = $content->paths;
    $cover = $content->addField($content->newsModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $shared = $content->record($content->categoryModel, ['name' => 'Travel']);
    $copy = TemporaryInstallation::copy($paths);
    $folder = jsonText(operation($paths, $content->session, 'assetFolders.create', ['name' => 'Covers']), 'folder.id');
    $photo = MediaFiles::asset($paths, $content->session, 'Cover Photo.jpg', MediaFiles::jpeg());
    operation($paths, $content->session, 'assets.update', ['id' => $photo, 'alt' => ['ca' => 'Una foto'], 'focalPoint' => ['x' => 0.25, 'y' => 0.5]]);
    operation($paths, $content->session, 'assets.move', ['ids' => [$photo], 'folder' => $folder]);
    $category = $content->record($content->categoryModel, ['name' => 'Food']);
    operation($paths, $content->session, 'records.update', ['id' => $shared, 'version' => versionOf($paths, $shared), 'values' => ['name' => 'Viatges']]);
    operation($paths, $content->session, 'project.logo.upload', ['data' => base64_encode(MediaFiles::png(96, 32)), 'type' => 'image/png']);
    operation($paths, $content->session, 'project.logo.upload', ['data' => base64_encode(MediaFiles::png(64, 64)), 'type' => 'image/png', 'image' => 'icon']);

    return [$content, $copy, ['shared' => $shared, 'category' => $category, 'photo' => $photo, 'folder' => $folder, 'cover' => $cover]];
}

function packageEnvironment(Paths $paths, Environment $environment): void
{
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $environment, $config->schemaEditing, $config->secret, $config->database));
}

it('exports a project package with the schema, the settings, the logo, and the icon, under a manifest with checksums', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    operation($paths, $content->session, 'project.settings.update', ['name' => 'Revista']);

    $file = packageExport($paths, $content->session, ['type' => 'project']);
    $entries = packageEntries($paths, $file);
    $manifest = packageManifest($entries);
    $settings = (array) json_decode($entries['project/settings.json'], true, 64, JSON_THROW_ON_ERROR);
    $applied = testContainer($paths)->schemaState()->appliedHash();

    expect($manifest)->toMatchArray([
        'format' => 1,
        'type' => 'project',
        'croonVersion' => Application::VERSION,
        'origin' => ['installationId' => '019a8b7c-0000-7000-8000-000000000000', 'name' => 'Revista', 'environment' => 'development'],
        'schemaHash' => $applied,
        'requirements' => ['php' => '8.3.0', 'extensions' => ['dom']],
        'contains' => ['project' => true, 'content' => false, 'media' => false, 'personalData' => false, 'users' => false, 'secrets' => false],
        'encryption' => null,
    ])
        ->and($manifest['packageId'])->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and(array_keys($entries))->toContain('schema/project.json', 'schema/models/news.json', 'project/settings.json', 'project/logo.png', 'project/icon.png', 'manifest.json')
        ->and(preg_grep('#^(content|media|private)/#', array_keys($entries)))->toBe([])
        ->and($settings)->toMatchArray(['name' => 'Revista', 'logo' => 'project/logo.png', 'logoDark' => null, 'icon' => 'project/icon.png', 'syncRetentionDays' => 30, 'previewEntryUrl' => null])
        ->and(json(operation($paths, $content->session, 'packages.list'), 'packages.0'))->toMatchArray(['file' => $file, 'type' => 'project', 'source' => 'export', 'release' => null]);

    foreach ((array) $manifest['files'] as $listed) {
        $path = packageText($listed, 'path');

        expect(hash('sha256', $entries[$path]))->toBe(packageAt($listed, 'sha256'))
            ->and(strlen($entries[$path]))->toBe(packageAt($listed, 'size'));
    }
});

it('exports content: both versions of every record, the assets with their originals, and the folders', function (): void {
    [$content, , $ids] = packageInstallations();
    $paths = $content->paths;
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'cover' => $ids['photo']]);
    operation($paths, $content->session, 'records.update', ['id' => $news, 'version' => versionOf($paths, $news), 'values' => ['title' => ['ca' => 'Adéu', 'en' => 'Bye']]]);
    $draft = $content->record($content->newsModel, ['title' => ['ca' => 'Esborrany']], publish: false, locales: ['ca']);

    $file = packageExport($paths, $content->session, ['type' => 'content']);
    $entries = packageEntries($paths, $file);
    $records = array_column(packageLines($entries, 'content/records/news.jsonl'), null, 'id');
    $assets = packageLines($entries, 'content/assets.jsonl');
    $stored = testContainer($paths)->assets()->find($ids['photo']);

    expect(packageManifest($entries))->toMatchArray([
        'type' => 'content',
        'contains' => ['project' => false, 'content' => true, 'media' => true, 'personalData' => false, 'users' => false, 'secrets' => false],
    ])
        ->and(packageAt(packageManifest($entries), 'counts'))->toMatchArray(['records' => 4, 'assets' => 1, 'folders' => 1, 'mediaFiles' => 1])
        ->and(preg_grep('#^(schema|project|private)/#', array_keys($entries)))->toBe([])
        ->and($records[$news])->toMatchArray([
            'modelId' => $content->newsModel,
            'draft' => ['locales' => null, 'values' => [$content->fields['title'] => ['ca' => 'Adéu', 'en' => 'Bye'], $content->fields['featured'] => false, $ids['cover'] => $ids['photo']]],
        ])
        ->and(packageAt($records[$news], 'published.values.' . $content->fields['title']))->toBe(['ca' => 'Hola', 'en' => 'Hello'])
        ->and($records[$draft])->toMatchArray(['published' => null, 'publishedAt' => null])
        ->and(packageAt($records[$draft], 'draft.locales'))->toBe(['ca'])
        ->and($records[$news]['createdAt'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/')
        ->and($assets)->toHaveCount(1)
        ->and($assets[0])->toMatchArray(['id' => $ids['photo'], 'name' => 'Cover Photo.jpg', 'folderId' => $ids['folder'], 'alt' => ['ca' => 'Una foto'], 'focalPoint' => ['x' => 0.25, 'y' => 0.5]])
        ->and($entries[packageText($assets[0], 'file')] ?? null)->toBe((string) file_get_contents(testContainer($paths)->mediaFiles()->originalPath($stored ?? throw new LogicException())))
        ->and(json_decode($entries['content/folders.json'], true))->toBe([['id' => $ids['folder'], 'parentId' => null, 'name' => 'Covers']]);

    $withoutMedia = packageEntries($paths, packageExport($paths, $content->session, ['type' => 'content', 'media' => false]));

    expect(preg_grep('#^media/#', array_keys($withoutMedia)))->toBe([])
        ->and(packageLines($withoutMedia, 'content/assets.jsonl')[0]['file'])->toBeNull();
});

it('marks models with personal data in their file, as a safe change, and leaves their records out unless asked', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $marked = operation($paths, $content->session, 'models.update', ['id' => $content->categoryModel, 'personalData' => true]);
    $file = (array) json_decode((string) file_get_contents($paths->schema('models/category.json')), true, 64, JSON_THROW_ON_ERROR);
    $block = operation($paths, $content->session, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote', 'personalData' => true]);

    expect($marked->getStatusCode())->toBe(200)
        ->and(json($marked, 'model.personalData'))->toBeTrue()
        ->and(array_keys($file))->toBe(['id', 'apiKey', 'kind', 'label', 'description', 'publicRead', 'personalData', 'fields'])
        ->and(json($block, 'errors'))->toBe(['personalData' => 'invalid']);

    $locked = TemporaryInstallation::copy($paths);
    testContainer($locked)->schemaState()->markApplied(testContainer($locked)->schemaFiles()->load());
    file_put_contents($locked->schema('models/category.json'), str_replace("\"personalData\": true,\n    ", '', (string) file_get_contents($locked->schema('models/category.json'))));
    $changes = json(operation($locked, $content->session, 'schema.changes'), 'changes');

    expect($changes)->toHaveCount(1)
        ->and(packageAt((array) $changes, '0'))->toMatchArray(['kind' => 'model.changed', 'touchesData' => false, 'needsMigration' => false, 'details' => [['property' => 'personalData']]]);

    $left = packageEntries($paths, packageExport($paths, $content->session, ['type' => 'content']));
    $kept = packageEntries($paths, packageExport($paths, $content->session, ['type' => 'content', 'personalData' => true]));

    expect(array_keys($left))->not->toContain('content/records/category.jsonl')
        ->and(packageManifest($left)['excluded'])->toBe([['id' => $content->categoryModel, 'apiKey' => 'category']])
        ->and(packageAt(packageManifest($left), 'counts.records'))->toBe(1)
        ->and(packageLines($kept, 'content/records/category.jsonl'))->toHaveCount(2)
        ->and(packageAt(packageManifest($kept), 'contains.personalData'))->toBeTrue()
        ->and(packageManifest($kept)['excluded'])->toBe([]);
});

it('protects complete packages with a password, which also seals people and secrets when they are asked for', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    createUser($paths, Role::Editor, 'editor@example.com');
    $now = gmdate('Y-m-d H:i:s');
    operation($paths, $content->session, 'tokens.create', ['name' => 'Careful', 'role' => 'developer', 'destructive' => 'never']);
    testContainer($paths)->webhooks()->save(new Webhook('019a8b7c-0000-7000-8000-0000000000aa', 'Build', 'https://hooks.example.com/build/secret-key', 'https://hooks.example.com/…', [WebhookEvent::RecordPublished], [], PayloadFormat::Json, 'signing-secret', true, ['X-Key' => 'header-value'], false, true, 5, $now, $now), 'admin');

    $plainFile = packageExport($paths, $content->session, ['type' => 'complete']);
    $plain = packageEntries($paths, $plainFile);
    $plainManifest = PackageManifest::parse($plain['manifest.json']);

    expect(preg_grep('#^private/#', array_keys($plain)))->toBe([])
        ->and(packageAt(packageManifest($plain), 'encryption.files'))->toBe([])
        ->and($plainManifest->unlockedBy(PACKAGE_PASSWORD))->toBeTrue()
        ->and($plainManifest->unlockedBy('a wrong password here'))->toBeFalse()
        ->and($plainFile)->toMatch('/^package-\d{8}-\d{6}-[0-9a-f]{32}\.zip$/')
        ->and(json(operation($paths, $content->session, 'packages.create', ['type' => 'content', 'users' => true, 'password' => PACKAGE_PASSWORD]), 'errors'))->toBe(['users' => 'invalid'])
        ->and(json(operation($paths, $content->session, 'packages.create', ['type' => 'complete', 'release' => false]), 'errors'))->toBe(['password' => 'required'])
        ->and(json(operation($paths, $content->session, 'packages.create', ['type' => 'complete', 'secrets' => true]), 'errors'))->toBe(['password' => 'required'])
        ->and(json(operation($paths, $content->session, 'packages.create', ['type' => 'complete', 'users' => true, 'password' => 'short']), 'errors'))->toBe(['password' => 'too_short']);

    $sealed = packageEntries($paths, packageExport($paths, $content->session, ['type' => 'complete', 'users' => true, 'secrets' => true, 'password' => PACKAGE_PASSWORD]));
    $manifest = packageManifest($sealed);
    $box = PasswordBox::fromArray((array) $manifest['encryption']) ?? throw new LogicException('No box.');
    $key = $box->key(PACKAGE_PASSWORD);
    $people = (array) json_decode((string) PasswordBox::open($sealed['private/users.json'], $key), true, 64, JSON_THROW_ON_ERROR);
    $secrets = (array) json_decode((string) PasswordBox::open($sealed['private/secrets.json'], $key), true, 64, JSON_THROW_ON_ERROR);

    expect($manifest['encryption'])->toMatchArray(['algorithm' => 'argon2id13+xsalsa20poly1305', 'opsLimit' => 2, 'memLimit' => 67_108_864, 'files' => ['private/users.json', 'private/secrets.json']])
        ->and($manifest['contains'])->toMatchArray(['users' => true, 'secrets' => true])
        ->and(packageAt($manifest, 'requirements.extensions'))->toBe(['dom', 'sodium'])
        ->and(packageAt($manifest, 'counts'))->toMatchArray(['users' => 2, 'roles' => 0, 'webhooks' => 1])
        ->and($sealed['private/users.json'])->not->toContain('editor@example.com')
        ->and($sealed['private/secrets.json'])->not->toContain('signing-secret')
        ->and(PasswordBox::open($sealed['private/users.json'], $box->key('a wrong password here')))->toBeNull()
        ->and(array_column((array) $people['users'], 'email'))->toBe(['ada@example.com', 'editor@example.com'])
        ->and(packageAt($people, 'users.1.password_hash'))->toStartWith('$2y$')
        ->and(packageAt($secrets, 'webhooks.0'))->toMatchArray(['url' => 'https://hooks.example.com/build/secret-key', 'secret' => 'signing-secret', 'headers' => ['X-Key' => 'header-value']])
        ->and(implode('', $sealed))->not->toContain(str_repeat('a', 64));
});

/**
 * Calls operation `$name` with `$http` as the installation's outbound client.
 *
 * @param  array<string, mixed>  $input
 */
function packageCallWith(Paths $paths, FakeHttp $http, string $session, string $name, array $input): Response
{
    $request = Request::create('/api/admin/' . $name, 'POST', cookies: [Authenticator::SESSION_COOKIE => $session], content: json_encode((object) $input, JSON_THROW_ON_ERROR));
    $request->headers->set('Content-Type', 'application/json');

    return (new Application(new Container($paths, http: $http, packages: testContainerPackages())))->handle($request);
}

it('carries the signed release the feed offers in a complete package, for a server that has no Croon yet', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    $feed = 'https://updates.example.com/croon/stable.json';
    $release = FakeRelease::build($paths->storage('release-files'), '9.0.0', ['index.php' => "<?php // 9.0.0\n"]);
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, new UpdateConfig($feed, [base64_encode($release->publicKey)])));
    $http = new FakeHttp([$feed => 404]);

    $unavailable = packageCallWith($paths, $http, $content->session, 'packages.create', ['type' => 'complete', 'password' => PACKAGE_PASSWORD]);

    $http->answers = [
        $feed => $release->feed(),
        'https://updates.example.com/croon/croon-9.0.0.json' => $release->envelope,
        'https://updates.example.com/croon/croon-9.0.0.zip' => (string) file_get_contents($release->archive),
    ];
    $job = packageJob(packageCallWith($paths, $http, $content->session, 'packages.create', ['type' => 'complete', 'password' => PACKAGE_PASSWORD]));

    for ($batch = 0; in_array(packageAt($job, 'state'), ['checking', 'converting'], true) && $batch < 500; $batch++) {
        $job = packageJob(packageCallWith($paths, $http, $content->session, 'packages.run', ['id' => packageAt($job, 'id')]));
    }

    $entries = packageEntries($paths, packageText($job, 'report.package.file'));
    $listed = operation($paths, $content->session, 'packages.list');

    expect([$unavailable->getStatusCode(), json($unavailable, 'reason')])->toBe([409, 'release_unavailable'])
        ->and(json($listed, 'packages.0.release'))->toBe('9.0.0')
        ->and(json($listed, 'installer'))->toBe('https://updates.example.com/croon/install.php')
        ->and(packageAt($job, 'state'))->toBe('done')
        ->and(packageManifest($entries)['release'])->toBe(['version' => '9.0.0', 'manifest' => 'release/manifest.json', 'archive' => 'release/croon.zip'])
        ->and($entries['release/manifest.json'])->toBe($release->envelope)
        ->and($entries['release/croon.zip'])->toBe(file_get_contents($release->archive))
        ->and(PackageManifest::parse($entries['manifest.json'])->release)->toBe('9.0.0');
});

it('refuses packages that are damaged, newer, or not packages, and says why', function (): void {
    [$content, $copy] = packageInstallations();
    $paths = $content->paths;
    $file = packageExport($paths, $content->session, ['type' => 'content']);

    packageCopy($paths, $copy, $file);
    packageRewrite($copy, $file, static fn(array $entries): array => ['content/assets.jsonl' => strtr($entries['content/assets.jsonl'], ['Cover' => 'Cuber'])] + $entries);
    $damaged = packageInspect($copy, $content->session, $file);

    expect(packageAt($damaged, 'state'))->toBe('failed')
        ->and(packageAt($damaged, 'error'))->toBe('package_damaged')
        ->and(packageAt($damaged, 'report.problems'))->toBe([['path' => 'content/assets.jsonl', 'problem' => 'checksum']]);

    $manifest = static fn(array $change): callable => static fn(array $entries): array => ['manifest.json' => (string) json_encode([...packageManifest($entries), ...$change])] + $entries;
    packageCopy($paths, $copy, $file);
    packageRewrite($copy, $file, $manifest(['croonVersion' => '99.0.0']));
    $newer = packageInspect($copy, $content->session, $file);

    packageCopy($paths, $copy, $file);
    packageRewrite($copy, $file, $manifest(['format' => 2, 'croonVersion' => '3.0.0', 'type' => 'something new']));
    $newerFormat = packageInspect($copy, $content->session, $file);

    // Older ones, of another major too, and a newer patch of this minor are read.
    foreach (['0.5.0', implode('.', array_slice(explode('.', Application::VERSION), 0, 2)) . '.999'] as $version) {
        packageCopy($paths, $copy, $file);
        packageRewrite($copy, $file, $manifest(['croonVersion' => $version]));
        expect(packageAt(packageInspect($copy, $content->session, $file), 'state'))->toBe('checked');
    }

    packageCopy($paths, $copy, $file);
    packageRewrite($copy, $file, $manifest(['type' => 'backup']));
    $invalid = packageInspect($copy, $content->session, $file);

    packageCopy($paths, $copy, $file);
    packageRewrite($copy, $file, $manifest(['type' => 'project']));
    $mismatched = packageInspect($copy, $content->session, $file);

    packageCopy($paths, $copy, $file);
    packageRewrite($copy, $file, $manifest(['requirements' => ['php' => '8.3.0', 'extensions' => ['dom', 'croon_missing_extension']]]));
    $requirements = packageInspect($copy, $content->session, $file);

    expect([packageAt($newer, 'state'), packageAt($newer, 'error'), packageAt($newer, 'report.refusal')])->toBe(['failed', 'package_newer', ['version' => '99.0.0']])
        ->and([packageAt($newerFormat, 'error'), packageAt($newerFormat, 'report.refusal')])->toBe(['package_newer', ['version' => '3.0.0']])
        ->and(packageAt($invalid, 'error'))->toBe('package_invalid')
        ->and(packageAt($mismatched, 'error'))->toBe('package_invalid')
        ->and(packageAt($requirements, 'error'))->toBe('requirements')
        ->and(packageAt($requirements, 'report.refusal.extensions'))->toBe(['croon_missing_extension']);

    file_put_contents($copy->storage('packages/' . $file), 'not a zip');
    expect(packageAt(packageInspect($copy, $content->session, $file), 'error'))->toBe('package_invalid');
});

it('previews what importing a package would change, and recognises one imported before', function (): void {
    [$content, $copy, $ids] = packageInstallations();
    $file = packageExport($content->paths, $content->session, ['type' => 'complete']);
    packageCopy($content->paths, $copy, $file);
    $inspected = packageInspect($copy, $content->session, $file);
    $preview = (array) packageAt($inspected, 'report.preview');

    expect(packageAt($inspected, 'state'))->toBe('checked')
        ->and($preview)->toMatchArray(['parts' => ['project', 'content'], 'environment' => 'development', 'confirmation' => null, 'sameSchema' => true, 'people' => null, 'secrets' => null, 'imports' => []])
        ->and(packageAt($preview, 'project.files'))->toBe(['added' => [], 'changed' => [], 'removed' => []])
        ->and(packageAt($preview, 'project.changes'))->toBe([])
        ->and(packageAt($preview, 'project.settings'))->toBe(['logo', 'icon'])
        ->and(packageAt($preview, 'content.models.0'))->toMatchArray(['apiKey' => 'category', 'records' => 2, 'new' => 1, 'updated' => 1, 'unchanged' => 0, 'missing' => false, 'missingFields' => [], 'invalid' => 0])
        ->and(packageAt($preview, 'content.assets'))->toBe(['total' => 1, 'new' => 1, 'updated' => 0, 'unchanged' => 0, 'missingFiles' => 0]);

    $done = packageImport($copy, $content->session, $inspected);
    expect(packageAt($done, 'state'))->toBe('done');

    $again = packageInspect($copy, $content->session, $file);
    $refused = packageConfirm($copy, $content->session, $again);

    expect(packageAt($again, 'report.preview.imports.0'))->toMatchArray(['parts' => ['project', 'content'], 'environment' => 'development', 'actor' => ['type' => 'user', 'id' => testContainer($copy)->users()->findByEmail('ada@example.com')?->id, 'name' => 'Test Admin']])
        ->and(packageRefusal($refused))->toBe([409, 'package_imported'])
        ->and(packageAt(packageImport($copy, $content->session, $again, ['reimport' => true, 'parts' => ['content']]), 'state'))->toBe('done');

    $connection = testContainer($copy)->connection();
    $rows = $connection->fetchAll('SELECT package_id, parts, environment, outcome FROM ' . $connection->table('package_imports') . ' ORDER BY imported_at, id');

    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'parts'))->toBe(['project,content', 'content'])
        ->and(packageAt(json_decode(packageText($rows, '1.outcome'), true), 'content.records.category'))->toBe(['created' => 0, 'updated' => 0, 'unchanged' => 2])
        ->and(testContainer($copy)->records()->find($ids['category']))->not->toBeNull();
});

it('imports a project package as files pending in Changes, and refuses it while changes are pending', function (): void {
    [$content, $copy] = packageInstallations();
    $paths = $content->paths;
    $subtitle = $content->addField($content->newsModel, ['apiKey' => 'subtitle', 'type' => 'text', 'label' => 'Subtitle']);
    operation($paths, $content->session, 'project.settings.update', ['name' => 'Revista', 'accentColor' => '#336699']);
    $file = packageExport($paths, $content->session, ['type' => 'project']);
    packageCopy($paths, $copy, $file);

    $inspected = packageInspect($copy, $content->session, $file);
    $changes = (array) packageAt($inspected, 'report.preview.project.changes');

    expect(packageAt($inspected, 'report.preview.project.files.changed'))->toBe(['models/news.json'])
        ->and(array_column($changes, 'kind'))->toBe(['field.added'])
        ->and(packageAt($inspected, 'report.preview.project.settings'))->toBe(['name', 'accentColor', 'logo', 'icon'])
        ->and(packageAt($inspected, 'report.preview.content'))->toBeNull();

    $done = packageImport($copy, $content->session, $inspected);
    $pending = operation($copy, $content->session, 'schema.changes');

    expect(packageAt($done, 'state'))->toBe('done')
        ->and(packageAt($done, 'report.result.project'))->toBe(['files' => ['added' => [], 'changed' => ['models/news.json'], 'removed' => []], 'settings' => true, 'settingsSkipped' => false])
        ->and(file_get_contents($copy->schema('models/news.json')))->toBe(file_get_contents($paths->schema('models/news.json')))
        ->and(json($pending, 'inSync'))->toBeFalse()
        ->and(array_column((array) json($pending, 'changes'), 'kind'))->toBe(['field.added'])
        ->and(json($pending, 'changes.0.field.id'))->toBe($subtitle)
        ->and(testContainer($copy)->projectSettings()->get())->toMatchObject(['name' => 'Revista', 'accentColor' => '#336699'])
        ->and(testContainer($copy)->projectSettings()->get()->logo)->not->toBeNull()
        ->and(testContainer($copy)->projectSettings()->get()->icon)->toMatchObject(['width' => 64, 'height' => 64]);

    $refused = packageConfirm($copy, $content->session, packageInspect($copy, $content->session, $file), ['reimport' => true]);

    expect(packageRefusal($refused))->toBe([409, 'changes_pending']);
});

it('never writes a file of a package\'s schema that a server could run', function (): void {
    [$content, $copy] = packageInstallations();
    $file = packageExport($content->paths, $content->session, ['type' => 'project']);
    packageCopy($content->paths, $copy, $file);
    $script = '<?php echo 1;';
    packageRewrite($copy, $file, static function (array $entries) use ($script): array {
        $manifest = packageManifest($entries);
        $listed = array_values(array_filter((array) $manifest['files'], static fn(mixed $entry): bool => is_array($entry) && $entry['path'] === 'schema/project.json'))[0];
        $manifest['files'] = [...(array) $manifest['files'], ['path' => 'schema/models/run.php', 'sha256' => hash('sha256', $script), 'size' => strlen($script)] + $listed];

        return ['manifest.json' => (string) json_encode($manifest), 'schema/models/run.php' => $script] + $entries;
    });

    $done = packageImport($copy, $content->session, packageInspect($copy, $content->session, $file));

    expect(packageAt($done, 'state'))->toBe('done')
        ->and(is_file($copy->schema('models/run.php')))->toBeFalse();
});

it('keeps the images a package made before them leaves out, and removes those it names as none', function (): void {
    [$content] = packageInstallations();
    $container = testContainer($content->paths);
    $part = new ProjectSettingsPart($container->projectSettings(), $container->settings(), new SyncSettings($container->connection(), new SystemClock()), $container->previewSettings());
    $icon = $container->projectSettings()->get()->icon;

    $part->import(['name' => 'Older'], [], 'someone');

    expect($container->projectSettings()->get())->toMatchObject(['name' => 'Older', 'icon' => $icon])
        ->and($icon)->not->toBeNull();

    $part->import(['icon' => null], ['icon' => null], 'someone');

    expect($container->projectSettings()->get()->icon)->toBeNull()
        ->and($container->projectSettings()->get()->logo)->not->toBeNull();
});

it('carries the sample mark of records, which an import gives back to one edited since', function (): void {
    [$content, $copy] = packageInstallations();
    $sample = jsonText(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Lorem'], 'sample' => true, 'publish' => true]), 'record.id');
    $file = packageExport($content->paths, $content->session, ['type' => 'content']);
    packageCopy($content->paths, $copy, $file);
    packageEnvironment($copy, Environment::Staging);
    packageImport($copy, $content->session, packageInspect($copy, $content->session, $file));
    $arrived = testContainer($copy)->records()->find($sample);
    $samples = json(operation($copy, $content->session, 'samples.list'), 'models');

    // The client makes it theirs; the same package, imported again, replaces the record whole.
    $edited = operation($copy, $content->session, 'records.update', ['id' => $sample, 'version' => versionOf($copy, $sample), 'values' => ['name' => 'Our own category']]);
    packageImport($copy, $content->session, packageInspect($copy, $content->session, $file), ['reimport' => true]);
    $again = testContainer($copy)->records()->find($sample);

    expect($arrived?->sample)->toBeTrue()
        ->and($samples)->toBe([['modelId' => $content->categoryModel, 'samples' => 1, 'published' => 1, 'edited' => 0, 'linked' => 0]])
        ->and(json($edited, 'record.sample'))->toBeFalse()
        ->and($again?->sample)->toBeTrue()
        ->and($again?->draft)->toBe([$content->fields['name'] => 'Lorem']);
});

it('carries the sample mark of files, which an import gives back to one changed since', function (): void {
    [$content, $copy] = packageInstallations();
    $sample = jsonText(MediaFiles::create($content->paths, $content->session, 'Harbour.jpg', MediaFiles::jpeg(40, 30), ['sample' => true]), 'asset.id');
    $file = packageExport($content->paths, $content->session, ['type' => 'content', 'media' => true]);
    packageCopy($content->paths, $copy, $file);
    packageEnvironment($copy, Environment::Staging);
    packageImport($copy, $content->session, packageInspect($copy, $content->session, $file));
    $arrived = testContainer($copy)->assets()->find($sample);
    operation($copy, $content->session, 'assets.update', ['id' => $sample, 'alt' => ['ca' => 'El nostre port']]);
    $edited = testContainer($copy)->assets()->find($sample);
    packageImport($copy, $content->session, packageInspect($copy, $content->session, $file), ['reimport' => true]);

    expect($arrived?->sample)->toBeTrue()
        ->and($edited?->sample)->toBeFalse()
        ->and(testContainer($copy)->assets()->find($sample)?->sample)->toBeTrue();
});

it('carries a file of no known type by its own name, stored there under a harmless one', function (): void {
    [$content, $copy] = packageInstallations();
    $model = MediaFiles::asset($content->paths, $content->session, 'Chair.glb', "glTF\x02\0\0\0binary");
    $file = packageExport($content->paths, $content->session, ['type' => 'content', 'media' => true]);
    packageCopy($content->paths, $copy, $file);
    packageImport($copy, $content->session, packageInspect($copy, $content->session, $file));

    expect(packageEntries($content->paths, $file)["media/{$model}/chair.glb"])->toBe("glTF\x02\0\0\0binary")
        ->and(testContainer($copy)->assets()->find($model))->toMatchObject(['file' => 'chair.glb', 'mime' => 'application/octet-stream'])
        ->and(file_get_contents($copy->media("{$model}/r1/file.bin")))->toBe("glTF\x02\0\0\0binary");
});

it('keeps the type a file was stored with before its name counted', function (): void {
    [$content, $copy] = packageInstallations();
    $text = MediaFiles::asset($content->paths, $content->session, 'notes.txt', "Notes\n");
    $connection = testContainer($content->paths)->connection();
    $connection->execute('UPDATE ' . $connection->table('assets') . " SET name = 'notes.js' WHERE id = :id", ['id' => $text]);
    $file = packageExport($content->paths, $content->session, ['type' => 'content', 'media' => true]);
    packageCopy($content->paths, $copy, $file);
    packageImport($copy, $content->session, packageInspect($copy, $content->session, $file));

    expect(testContainer($copy)->assets()->find($text))->toMatchObject(['name' => 'notes.js', 'file' => 'notes.txt', 'mime' => 'text/plain']);
});

it('previews how many records go with each model the package does not have', function (): void {
    [$content, $copy] = packageInstallations();
    $file = packageExport($content->paths, $content->session, ['type' => 'project']);
    packageCopy($content->paths, $copy, $file);
    $extra = static fn(string $kind, string $apiKey): string => jsonText(operation($copy, $content->session, 'models.create', ['apiKey' => $apiKey, 'kind' => $kind, 'label' => 'Extra']), 'model.id');
    $collection = $extra('collection', 'extra');
    $extra('block', 'extraBlock');
    operation($copy, $content->session, 'fields.create', ['modelId' => $collection, 'apiKey' => 'name', 'type' => 'text', 'label' => 'Name']);

    foreach (['One', 'Two'] as $name) {
        operation($copy, $content->session, 'records.create', ['modelId' => $collection, 'values' => ['name' => $name]]);
    }

    // A form's records are its submissions, which would go with it too.
    testPackages([new FormsPackage()]);
    $form = $extra('form', 'contact');
    operation($copy, $content->session, 'fields.create', ['modelId' => $form, 'apiKey' => 'name', 'type' => 'text', 'label' => 'Name']);
    $sent = (new Application(testContainer($copy)))->handle(Request::create('/api/' . FormsPackage::ENDPOINT . '/contact', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"name":"Ada"}'));

    $project = (array) packageAt(packageInspect($copy, $content->session, $file), 'report.preview.project');

    expect($sent->isSuccessful())->toBeTrue()
        ->and(array_column((array) $project['changes'], 'kind'))->toContain('model.removed')
        ->and($project['removedRecords'])->toEqual([$collection => 2, $form => 1])
        ->and($project['valid'])->toBeTrue()
        // The package has no migration that deletes those records, so applying would be refused.
        ->and($project['blocked'])->toBeTrue();

    $run = static function (Response $started, string $until) use ($copy, $content): mixed {
        $job = packageJob($started);

        while (in_array(packageAt($job, 'state'), ['checking', 'converting'], true) && packageAt($job, 'error') === null) {
            $job = packageJob(operation($copy, $content->session, 'jobs.run', ['id' => packageAt($job, 'id')]));
        }

        expect(packageAt($job, 'state'))->toBe($until);

        return packageAt($job, 'id');
    };

    // Deleted here first, as the preview proposes, the package imports and applies.
    $run(operation($copy, $content->session, 'models.delete', ['id' => $collection, 'deleteRecords' => true, 'confirm' => 'extra']), 'done');
    $run(operation($copy, $content->session, 'models.delete', ['id' => $form, 'deleteRecords' => true, 'confirm' => 'contact']), 'done');
    $again = packageInspect($copy, $content->session, $file);

    expect(packageAt($again, 'report.preview.project.blocked'))->toBeFalse();
    packageImport($copy, $content->session, $again, ['parts' => ['project']]);

    $hash = json(operation($copy, $content->session, 'schema.changes'), 'hash');
    $apply = $run(operation($copy, $content->session, 'schema.apply', ['hash' => $hash]), 'checked');
    $run(operation($copy, $content->session, 'jobs.confirm', ['id' => $apply]), 'done');
    expect(json(operation($copy, $content->session, 'schema.changes'), 'inSync'))->toBeTrue();
});

it('previews a model deleted with its records as one the package can delete here too', function (): void {
    [$content, $copy] = packageInstallations();
    $record = ['title' => ['ca' => 'Un', 'en' => 'One']];
    $content->record($content->newsModel, $record);
    operation($copy, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => $record]);
    $delete = packageJob(operation($content->paths, $content->session, 'models.delete', ['id' => $content->newsModel, 'deleteRecords' => true, 'confirm' => 'news']));

    while (packageAt($delete, 'state') === 'converting' && packageAt($delete, 'error') === null) {
        $delete = packageJob(operation($content->paths, $content->session, 'jobs.run', ['id' => packageAt($delete, 'id')]));
    }

    expect(packageAt($delete, 'state'))->toBe('done');
    $file = packageExport($content->paths, $content->session, ['type' => 'project']);
    packageCopy($content->paths, $copy, $file);

    $project = (array) packageAt(packageInspect($copy, $content->session, $file), 'report.preview.project');
    $removed = array_values(array_filter((array) $project['changes'], static fn(mixed $change): bool => is_array($change) && $change['kind'] === 'model.removed'));

    expect($removed)->toHaveCount(1)
        ->and($removed[0])->toMatchArray(['needsMigration' => true, 'covered' => true])
        ->and($project['removedRecords'])->toBe([$content->newsModel => 1])
        ->and($project['blocked'])->toBeFalse();

    packageRewrite($content->paths, $file, static function (array $entries): array {
        foreach (array_keys($entries) as $path) {
            if (str_starts_with((string) $path, 'schema/migrations/')) {
                $entries[$path] = '{';
            }
        }

        return packageResigned($entries);
    });
    packageCopy($content->paths, $copy, $file);

    expect(packageAt(packageInspect($copy, $content->session, $file), 'report.preview.project.valid'))->toBeFalse();
});

it('carries that someone else edited a sample, which its history here does not tell', function (): void {
    [$content, $copy] = packageInstallations();
    $sample = jsonText(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Lorem'], 'sample' => true]), 'record.id');
    createUser($content->paths, Role::Editor, 'grace@example.com');
    operation($content->paths, signIn($content->paths, 'grace@example.com'), 'records.update', ['id' => $sample, 'version' => versionOf($content->paths, $sample), 'values' => ['name' => 'Written by the client']]);
    $file = packageExport($content->paths, $content->session, ['type' => 'content']);
    packageCopy($content->paths, $copy, $file);
    packageImport($copy, $content->session, packageInspect($copy, $content->session, $file));

    expect(testContainer($copy)->records()->find($sample)?->sampleEdited)->toBeTrue()
        ->and(json(operation($copy, $content->session, 'samples.list'), 'models'))->toBe([['modelId' => $content->categoryModel, 'samples' => 1, 'published' => 0, 'edited' => 1, 'linked' => 0]]);
});

it('imports content by UUID: replaces records and assets here, adds new ones, and keeps those only here', function (): void {
    [$content, $copy, $ids] = packageInstallations();
    $paths = $content->paths;
    $onlyHere = json(operation($copy, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Local']]), 'record.id');
    $snapshot = request('GET', '/api/sync', $copy->root);
    $cursor = jsonText($snapshot, 'meta.cursor');
    $source = testContainer($paths)->records()->find($ids['category']);

    $file = packageExport($paths, $content->session, ['type' => 'content']);
    packageCopy($paths, $copy, $file);
    $done = packageImport($copy, $content->session, packageInspect($copy, $content->session, $file));
    $records = testContainer($copy)->records();
    $shared = $records->find($ids['shared']);
    $created = $records->find($ids['category']);
    $asset = testContainer($copy)->assets()->find($ids['photo']);
    $changes = request('GET', '/api/sync?' . http_build_query(['cursor' => $cursor]), $copy->root);

    expect(packageAt($done, 'state'))->toBe('done')
        ->and(packageAt($done, 'report.result.content'))->toMatchArray(['folders' => ['created' => 1, 'updated' => 0], 'assets' => ['created' => 1]])
        ->and(packageAt($done, 'report.result.content.records.category'))->toBe(['created' => 1, 'updated' => 1, 'unchanged' => 0])
        ->and(packageAt($done, 'report.result.content.records.news'))->toBe(['created' => 0, 'updated' => 0, 'unchanged' => 0])
        ->and($shared?->draft)->toBe([$content->fields['name'] => 'Viatges'])
        ->and($shared?->published)->toBe([$content->fields['name'] => 'Travel'])
        ->and([$created?->createdAt, $created?->position, $created?->published])->toBe([$source?->createdAt, $source?->position, $source?->published])
        ->and(is_string($onlyHere) ? $records->find($onlyHere) : null)->not->toBeNull()
        ->and($asset)->toMatchObject(['name' => 'Cover Photo.jpg', 'folderId' => $ids['folder'], 'alt' => ['ca' => 'Una foto']])
        ->and(is_file(testContainer($copy)->mediaFiles()->originalPath($asset ?? throw new LogicException())))->toBeTrue()
        ->and(array_column((array) json($changes, 'data'), 'id'))->toContain($ids['category']);

    // Importing again changes nothing more: the same UUIDs are written again.
    packageImport($copy, $content->session, packageInspect($copy, $content->session, $file), ['reimport' => true]);
    expect(testContainer($copy)->assets()->count())->toBe(1)
        ->and($records->countForModel($content->categoryModel))->toBe(3);
});

it('counts what already is the package\'s as unchanged, before and after importing, and leaves it untouched', function (): void {
    [$content, $copy, $ids] = packageInstallations();
    $file = packageExport($content->paths, $content->session, ['type' => 'complete']);
    packageCopy($content->paths, $copy, $file);
    packageImport($copy, $content->session, packageInspect($copy, $content->session, $file));
    $records = testContainer($copy)->records();
    $version = $records->find($ids['category'])?->version;
    $cursor = jsonText(request('GET', '/api/sync', $copy->root), 'meta.cursor');

    $again = packageInspect($copy, $content->session, $file);
    $done = packageImport($copy, $content->session, $again, ['reimport' => true]);
    $changes = request('GET', '/api/sync?' . http_build_query(['cursor' => $cursor]), $copy->root);

    expect(packageAt($again, 'report.preview.project.files'))->toBe(['added' => [], 'changed' => [], 'removed' => []])
        ->and(packageAt($again, 'report.preview.content.models.0'))->toMatchArray(['apiKey' => 'category', 'records' => 2, 'new' => 0, 'updated' => 0, 'unchanged' => 2])
        ->and(packageAt($again, 'report.preview.content.assets'))->toBe(['total' => 1, 'new' => 0, 'updated' => 0, 'unchanged' => 1, 'missingFiles' => 0])
        ->and(packageAt($done, 'report.result.project.files'))->toBe(['added' => [], 'changed' => [], 'removed' => []])
        ->and(packageAt($done, 'report.result.content.records.category'))->toBe(['created' => 0, 'updated' => 0, 'unchanged' => 2])
        ->and(packageAt($done, 'report.result.content.assets'))->toBe(['unchanged' => 1])
        ->and(packageAt($done, 'report.result.content.folders'))->toBe(['created' => 0, 'updated' => 0])
        ->and($records->find($ids['category'])?->version)->toBe($version)
        ->and(json($changes, 'data'))->toBe([]);

    // One record and the asset's alt text changed here: only they are updated.
    operation($copy, $content->session, 'records.update', ['id' => $ids['category'], 'version' => versionOf($copy, $ids['category']), 'values' => ['name' => 'Local']]);
    operation($copy, $content->session, 'assets.update', ['id' => $ids['photo'], 'alt' => ['ca' => 'Una altra']]);
    $changed = packageInspect($copy, $content->session, $file);
    $restored = packageImport($copy, $content->session, $changed, ['reimport' => true]);

    expect(packageAt($changed, 'report.preview.content.models.0'))->toMatchArray(['new' => 0, 'updated' => 1, 'unchanged' => 1])
        ->and(packageAt($changed, 'report.preview.content.assets'))->toMatchArray(['new' => 0, 'updated' => 1, 'unchanged' => 0])
        ->and(packageAt($restored, 'report.result.content.records.category'))->toBe(['created' => 0, 'updated' => 1, 'unchanged' => 1])
        ->and(packageAt($restored, 'report.result.content.assets'))->toBe(['updated' => 1])
        ->and($records->find($ids['category'])?->draft)->toBe([$content->fields['name'] => 'Food'])
        ->and(testContainer($copy)->assets()->find($ids['photo'])?->alt)->toBe(['ca' => 'Una foto']);
});

it('replaces an asset\'s file changed where the package was made, counting it as updated', function (): void {
    [$content, $copy, $ids] = packageInstallations();
    $first = packageExport($content->paths, $content->session, ['type' => 'content']);
    packageCopy($content->paths, $copy, $first);
    packageImport($copy, $content->session, packageInspect($copy, $content->session, $first));
    $before = testContainer($copy)->assets()->find($ids['photo']);

    // The same texts and folder, another file.
    operation($content->paths, $content->session, 'assets.replace', ['id' => $ids['photo'], 'upload' => MediaFiles::upload($content->paths, $content->session, 'Cover Photo.jpg', MediaFiles::jpeg(500, 300))]);
    $source = testContainer($content->paths)->assets()->find($ids['photo']) ?? throw new LogicException();
    $second = packageExport($content->paths, $content->session, ['type' => 'content']);
    packageCopy($content->paths, $copy, $second);
    $inspected = packageInspect($copy, $content->session, $second);
    $done = packageImport($copy, $content->session, $inspected, ['reimport' => true]);
    $after = testContainer($copy)->assets()->find($ids['photo']) ?? throw new LogicException();

    expect($source->hash)->not->toBe($before?->hash)
        ->and(packageAt($inspected, 'report.preview.content.assets'))->toBe(['total' => 1, 'new' => 0, 'updated' => 1, 'unchanged' => 0, 'missingFiles' => 0])
        ->and(packageAt($done, 'report.result.content.assets'))->toBe(['updated' => 1])
        ->and($after->hash)->not->toBe($before?->hash)
        ->and([$after->width, $after->height])->toBe([500, 300])
        ->and($after)->toMatchObject(['alt' => ['ca' => 'Una foto'], 'folderId' => $ids['folder']])
        ->and(file_get_contents(testContainer($copy)->mediaFiles()->originalPath($after)))->toBe(file_get_contents(testContainer($content->paths)->mediaFiles()->originalPath($source)));
});

it('refuses content this installation\'s applied schema does not accept', function (): void {
    [$content, $copy] = packageInstallations();
    $paths = $content->paths;
    $subtitle = $content->addField($content->newsModel, ['apiKey' => 'subtitle', 'type' => 'text', 'label' => 'Subtitle']);
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'subtitle' => 'Nou']);
    $file = packageExport($paths, $content->session, ['type' => 'content']);
    packageCopy($paths, $copy, $file);

    $inspected = packageInspect($copy, $content->session, $file);
    $refused = packageConfirm($copy, $content->session, $inspected);

    expect(packageAt($inspected, 'report.preview.sameSchema'))->toBeFalse()
        ->and(packageAt($inspected, 'report.preview.content.models.2'))->toMatchArray(['apiKey' => 'news', 'new' => 1, 'missingFields' => [$subtitle]])
        ->and([...packageRefusal($refused), json($refused, 'models.0.missingFields')])->toBe([409, 'schema_mismatch', [$subtitle]]);
});

it('takes records with blocks when the schema here is another one', function (): void {
    $content = ContentFixture::create();
    $paths = $content->paths;
    $button = jsonText(operation($paths, $content->session, 'models.create', ['apiKey' => 'button', 'kind' => 'block', 'label' => 'Button']), 'model.id');
    $label = $content->addField($button, ['apiKey' => 'label', 'type' => 'text', 'label' => 'Label']);
    $buttons = $content->addField($content->categoryModel, ['apiKey' => 'buttons', 'type' => 'blocks', 'label' => 'Buttons', 'settings' => ['models' => [$button]]]);
    $copy = TemporaryInstallation::copy($paths);
    $content->addField($content->newsModel, ['apiKey' => 'subtitle', 'type' => 'text', 'label' => 'Subtitle']);
    $record = $content->record($content->categoryModel, ['name' => 'Food', 'buttons' => [['type' => 'button', 'values' => ['label' => 'Read']]]]);
    $file = packageExport($paths, $content->session, ['type' => 'content']);
    packageCopy($paths, $copy, $file);

    $inspected = packageInspect($copy, $content->session, $file);
    $done = packageImport($copy, $content->session, $inspected);

    expect(packageAt($inspected, 'report.preview.sameSchema'))->toBeFalse()
        ->and(packageAt($inspected, 'report.preview.content.models.0'))->toMatchArray(['apiKey' => 'category', 'new' => 1, 'invalid' => 0])
        ->and(packageAt($done, 'state'))->toBe('done')
        ->and(packageAt(testContainer($copy)->records()->find($record)?->draft, "{$buttons}.0.values"))->toBe([$label => 'Read']);
});

it('imports content into production only when the project\'s name is typed', function (): void {
    [$content, $copy] = packageInstallations();
    packageEnvironment($copy, Environment::Production);
    $file = packageExport($content->paths, $content->session, ['type' => 'content']);
    packageCopy($content->paths, $copy, $file);
    $inspected = packageInspect($copy, $content->session, $file);
    $name = testContainer($copy)->projectSettings()->get()->name;

    $missing = packageConfirm($copy, $content->session, $inspected);
    $wrong = packageConfirm($copy, $content->session, $inspected, ['confirmation' => 'Another']);

    expect(packageAt($inspected, 'report.preview'))->toMatchArray(['environment' => 'production', 'confirmation' => $name])
        ->and(packageRefusal($missing))->toBe([409, 'confirmation_required'])
        ->and(packageRefusal($wrong))->toBe([409, 'confirmation_required'])
        ->and(packageAt(packageImport($copy, $content->session, $inspected, ['confirmation' => $name]), 'state'))->toBe('done');
});

it('imports people and secrets with the package\'s password, never touching the account of whoever imports', function (): void {
    [$content, $copy] = packageInstallations();
    $paths = $content->paths;
    createUser($paths, Role::Editor, 'editor@example.com');
    operation($paths, $content->session, 'profile.update', ['name' => 'Ada Renamed', 'email' => 'ada@example.com']);
    $now = gmdate('Y-m-d H:i:s');
    operation($paths, $content->session, 'tokens.create', ['name' => 'Careful', 'role' => 'developer', 'destructive' => 'never']);
    testContainer($paths)->webhooks()->save(new Webhook('019a8b7c-0000-7000-8000-0000000000aa', 'Build', 'https://hooks.example.com/build/secret-key', 'https://hooks.example.com/…', [WebhookEvent::RecordPublished], [], PayloadFormat::Json, 'signing-secret', true, [], false, true, 5, $now, $now), 'admin');
    $file = packageExport($paths, $content->session, ['type' => 'complete', 'users' => true, 'secrets' => true, 'password' => PACKAGE_PASSWORD]);
    packageCopy($paths, $copy, $file);
    $inspected = packageInspect($copy, $content->session, $file);

    $withoutPassword = packageConfirm($copy, $content->session, $inspected, ['parts' => ['people']]);
    $wrongPassword = packageConfirm($copy, $content->session, $inspected, ['parts' => ['people'], 'password' => 'not the password']);

    expect(packageAt($inspected, 'report.preview'))->toMatchArray(['parts' => ['project', 'content', 'people', 'secrets'], 'people' => ['users' => 2, 'roles' => 0], 'secrets' => ['webhooks' => 1, 'tokens' => 1]])
        ->and([$withoutPassword->getStatusCode(), json($withoutPassword, 'errors')])->toBe([422, ['password' => 'required']])
        ->and(packageRefusal($wrongPassword))->toBe([409, 'package_password'])
        ->and(testContainer($copy)->users()->findByEmail('editor@example.com'))->toBeNull();

    $done = packageImport($copy, $content->session, $inspected, ['parts' => ['people', 'secrets'], 'password' => PACKAGE_PASSWORD]);
    $webhook = testContainer($copy)->webhooks()->all()[0] ?? null;

    expect(packageAt($done, 'state'))->toBe('done')
        ->and(packageAt($done, 'report.result.people.users'))->toBe(['created' => 1, 'updated' => 0, 'skipped' => [['email' => 'ada@example.com', 'reason' => 'current_account']]])
        ->and(testContainer($copy)->users()->findByEmail('ada@example.com')?->name)->toBe('Test Admin')
        ->and(testContainer($copy)->users()->findByCredentials('editor@example.com', TEST_PASSWORD))->not->toBeNull()
        ->and($webhook)->toMatchObject(['id' => '019a8b7c-0000-7000-8000-0000000000aa', 'url' => 'https://hooks.example.com/build/secret-key', 'secret' => 'signing-secret', 'unreadable' => []])
        // A token keeps what it does with destructive operations.
        ->and(testContainer($copy)->tokens()->all()[0] ?? null)->toMatchObject(['name' => 'Careful', 'destructive' => DestructiveCalls::Never]);
});

/**
 * Downloads package `$file` as the panel does, with a session, or with an API token.
 */
function packageDownload(Paths $paths, string $file, string $session = '', string $token = ''): Response
{
    return request(
        'GET',
        '/api/admin/packages/' . $file,
        $paths->root,
        server: $token === '' ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $token],
        cookies: $session === '' ? [] : [Authenticator::SESSION_COOKIE => $session],
    );
}

/**
 * Uploads `$bytes` as a package in one chunk and adds it with `packages.upload`.
 *
 * @return array{string, Response} the upload's ID and the operation's answer
 */
function packageUpload(Paths $paths, string $session, string $bytes): array
{
    $id = jsonText(MediaFiles::send($paths, $session, 'POST', '/api/admin/uploads', json: ['name' => 'package.zip', 'size' => strlen($bytes), 'purpose' => 'package']), 'upload.id');
    MediaFiles::chunk($paths, $session, $id, 0, $bytes);

    return [$id, operation($paths, $session, 'packages.upload', ['upload' => $id])];
}

/**
 * The files of the packages `packages.list` shows to `$session`.
 *
 * @return list<mixed>
 */
function packageListed(Paths $paths, string $session): array
{
    return array_column((array) json(operation($paths, $session, 'packages.list'), 'packages'), 'file');
}

it('lets developers make and import project packages, leaving the project settings to admins', function (): void {
    [$content, $copy] = packageInstallations();
    $paths = $content->paths;
    createUser($paths, Role::Developer, 'dev@example.com');
    createUser($copy, Role::Developer, 'dev@example.com');
    $source = signIn($paths, 'dev@example.com');
    $developer = signIn($copy, 'dev@example.com');
    $content->addField($content->newsModel, ['apiKey' => 'subtitle', 'type' => 'text', 'label' => 'Subtitle']);
    operation($paths, $content->session, 'project.settings.update', ['name' => 'Revista']);
    $name = testContainer($copy)->projectSettings()->get()->name;

    $file = packageExport($paths, $source, ['type' => 'project']);
    packageCopy($paths, $copy, $file);
    $inspected = packageInspect($copy, $developer, $file);
    $done = packageImport($copy, $developer, $inspected);

    expect(packageListed($paths, $source))->toBe([$file])
        ->and(packageEntries($paths, $file))->toHaveKey('project/settings.json')
        ->and(packageDownload($paths, $file, $source)->getStatusCode())->toBe(200)
        ->and(packageAt($inspected, 'report.preview.project.settings'))->toBe(['name', 'logo', 'icon'])
        ->and(packageAt($inspected, 'report.preview.project.settingsUnavailable'))->toBe('admins_only')
        ->and(packageAt($done, 'state'))->toBe('done')
        ->and(packageAt($done, 'report.result.project'))->toBe(['files' => ['added' => [], 'changed' => ['models/news.json'], 'removed' => []], 'settings' => false, 'settingsSkipped' => true])
        ->and(file_get_contents($copy->schema('models/news.json')))->toBe(file_get_contents($paths->schema('models/news.json')))
        ->and(json(operation($copy, $developer, 'schema.changes'), 'inSync'))->toBeFalse()
        ->and(testContainer($copy)->projectSettings()->get()->name)->toBe($name)
        ->and(testContainer($copy)->projectSettings()->get()->logo)->toBeNull()
        ->and(testContainer($copy)->projectSettings()->get()->icon)->toBeNull()
        ->and(packageAt(packageInspect($copy, $content->session, $file), 'report.preview.project.settingsUnavailable'))->toBeNull();
});

it('imports the project settings only when both whoever inspects and whoever confirms are admins', function (): void {
    [$content, $copy] = packageInstallations();
    $paths = $content->paths;
    createUser($copy, Role::Developer, 'dev@example.com');
    $developer = signIn($copy, 'dev@example.com');
    operation($paths, $content->session, 'project.settings.update', ['name' => 'Revista']);
    $file = packageExport($paths, $content->session, ['type' => 'project']);
    packageCopy($paths, $copy, $file);
    $name = testContainer($copy)->projectSettings()->get()->name;

    $byAdmin = packageInspect($copy, $content->session, $file);
    $confirmedByDeveloper = packageImport($copy, $developer, $byAdmin);
    $byDeveloper = packageInspect($copy, $developer, $file);
    $confirmedByAdmin = packageImport($copy, $content->session, $byDeveloper, ['reimport' => true]);

    expect(packageAt($byAdmin, 'report.preview.project.settingsUnavailable'))->toBeNull()
        ->and(packageAt($confirmedByDeveloper, 'report.result.project'))->toBe(['files' => ['added' => [], 'changed' => [], 'removed' => []], 'settings' => false, 'settingsSkipped' => true])
        ->and(packageAt($byDeveloper, 'report.preview.project.settingsUnavailable'))->toBe('admins_only')
        ->and(packageAt($confirmedByAdmin, 'report.result.project'))->toBe(['files' => ['added' => [], 'changed' => [], 'removed' => []], 'settings' => false, 'settingsSkipped' => true])
        ->and(testContainer($copy)->projectSettings()->get()->name)->toBe($name);
});

it('never cancels an inspection of a package someone may not handle, nor prunes their packages', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    createUser($paths, Role::Developer, 'dev@example.com');
    $developer = signIn($paths, 'dev@example.com');
    operation($paths, $content->session, 'project.settings.update', ['keepBackups' => 1]);
    $complete = packageExport($paths, $content->session, ['type' => 'complete']);
    $inspection = packageInspect($paths, $content->session, $complete);
    $project = packageExport($paths, $developer, ['type' => 'project']);

    expect(packageRefusal(operation($paths, $developer, 'packages.inspect', ['file' => $project])))->toBe([409, 'import_running'])
        ->and(testContainer($paths)->jobs()->find(packageText($inspection, 'id'))?->state)->toBe(JobState::Checked);

    operation($paths, $content->session, 'packages.cancel', ['id' => packageAt($inspection, 'id')]);
    $next = packageRun($paths, $developer, packageJob(operation($paths, $developer, 'packages.create', ['type' => 'project'])));
    $stored = array_map(static fn(Package $package): string => $package->file, testContainer($paths)->packageStore()->all());

    expect(packageAt($next, 'report.removed'))->toBe([$project])
        ->and($stored)->toContain($complete)
        ->and($stored)->not->toContain($project)
        ->and(packageAt(packageRun($paths, $content->session, packageJob(operation($paths, $content->session, 'packages.create', ['type' => 'project']))), 'report.removed'))->toContain($complete);
});

it('keeps uploads for packages and for media apart, so no package upload becomes an asset', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    createUser($paths, Role::Developer, 'dev@example.com');
    $developer = signIn($paths, 'dev@example.com');
    $start = static fn(string $name, int $size, string $purpose = 'media'): string => jsonText(MediaFiles::send($paths, $developer, 'POST', '/api/admin/uploads', json: ['name' => $name, 'size' => $size, 'purpose' => $purpose]), 'upload.id');
    $png = MediaFiles::png();
    $asPackage = $start('large.png', strlen($png), 'package');
    MediaFiles::chunk($paths, $developer, $asPackage, 0, $png);
    $asMedia = $start('p.zip', strlen($png));
    MediaFiles::chunk($paths, $developer, $asMedia, 0, $png);
    $asset = $start('a.png', strlen($png));
    MediaFiles::chunk($paths, $developer, $asset, 0, $png);

    expect(json(operation($paths, $developer, 'assets.create', ['upload' => $asPackage]), 'errors'))->toBe(['upload' => 'unknown'])
        ->and(json(operation($paths, $developer, 'assets.replace', ['id' => MediaFiles::asset($paths, $developer, 'b.png', $png), 'upload' => $asPackage]), 'errors'))->toBe(['upload' => 'unknown'])
        ->and(json(operation($paths, $developer, 'packages.upload', ['upload' => $asMedia]), 'errors'))->toBe(['upload' => 'not_found'])
        ->and(operation($paths, $developer, 'assets.create', ['upload' => $asset, 'allowDuplicate' => true])->getStatusCode())->toBe(200);
});

it('lets API tokens with a developer role run the package operations, downloading only from the panel', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    $token = jsonText(operation($paths, $content->session, 'tokens.create', ['name' => 'Agent', 'role' => 'developer', 'readOnly' => false]), 'secret');
    $complete = packageExport($paths, $content->session, ['type' => 'complete']);
    $file = packageExport($paths, $token, ['type' => 'project']);

    expect(packageListed($paths, $token))->toBe([$file])
        ->and(packageAt(packageInspect($paths, $token, $file), 'state'))->toBe('checked')
        ->and(operation($paths, $token, 'packages.delete', ['file' => $complete])->getStatusCode())->toBe(404)
        ->and(packageRefusal(operation($paths, $token, 'packages.create', ['type' => 'complete', 'password' => PACKAGE_PASSWORD])))->toBe([403, 'forbidden'])
        ->and(json(packageDownload($paths, $file, token: $token), 'reason'))->toBe('sessions_only');
});

it('lets developers make and import content packages', function (): void {
    [$content, $copy, $ids] = packageInstallations();
    $paths = $content->paths;
    createUser($paths, Role::Developer, 'dev@example.com');
    createUser($copy, Role::Developer, 'dev@example.com');
    $developer = signIn($copy, 'dev@example.com');

    $file = packageExport($paths, signIn($paths, 'dev@example.com'), ['type' => 'content']);
    packageCopy($paths, $copy, $file);
    $done = packageImport($copy, $developer, packageInspect($copy, $developer, $file));

    expect(packageAt($done, 'state'))->toBe('done')
        ->and(testContainer($copy)->records()->find($ids['category']))->not->toBeNull()
        ->and(testContainer($copy)->assets()->find($ids['photo']))->not->toBeNull();
});

it('keeps complete packages and their jobs from those without the project permission, as if missing', function (): void {
    [$content, $copy] = packageInstallations();
    $paths = $content->paths;
    createUser($paths, Role::Developer, 'dev@example.com');
    createUser($copy, Role::Developer, 'dev@example.com');
    $developer = signIn($paths, 'dev@example.com');
    $complete = packageExport($paths, $content->session, ['type' => 'complete']);
    $project = packageExport($paths, $content->session, ['type' => 'project']);
    $inspection = packageJob(operation($paths, $content->session, 'packages.inspect', ['file' => $complete]));
    $export = packageJob(operation($paths, $content->session, 'packages.create', ['type' => 'complete', 'password' => PACKAGE_PASSWORD, 'release' => false]));
    $listed = operation($paths, $developer, 'packages.list');

    expect(array_column((array) json($listed, 'packages'), 'file'))->toBe([$project])
        ->and(json($listed, 'export'))->toBeNull()
        ->and(json($listed, 'import'))->toBeNull()
        ->and(json(operation($paths, $content->session, 'packages.list'), 'export.id'))->toBe(packageAt($export, 'id'))
        ->and(packageRefusal(operation($paths, $developer, 'packages.create', ['type' => 'complete', 'password' => PACKAGE_PASSWORD])))->toBe([403, 'forbidden'])
        ->and(packageRefusal(operation($paths, $developer, 'packages.create', ['type' => 'project'])))->toBe([409, 'backup_running'])
        ->and(packageDownload($paths, $complete, $developer)->getStatusCode())->toBe(404);

    foreach (['packages.inspect' => ['file' => $complete], 'packages.delete' => ['file' => $complete], 'packages.run' => ['id' => packageAt($export, 'id')], 'packages.cancel' => ['id' => packageAt($inspection, 'id')], 'packages.import' => ['id' => packageAt($inspection, 'id')]] as $name => $input) {
        expect(operation($paths, $developer, $name, $input)->getStatusCode())->toBe(404, $name);
    }

    $copyDeveloper = signIn($copy, 'dev@example.com');
    [$upload, $refused] = packageUpload($copy, $copyDeveloper, (string) file_get_contents($paths->storage('packages/' . $complete)));

    expect(packageRefusal($refused))->toBe([403, 'forbidden'])
        ->and(MediaFiles::send($copy, $copyDeveloper, 'GET', '/api/admin/uploads/' . $upload)->getStatusCode())->toBe(404)
        ->and(testContainer($copy)->packageStore()->all())->toBe([])
        ->and(json(packageUpload($copy, $content->session, (string) file_get_contents($paths->storage('packages/' . $complete)))[1], 'package.type'))->toBe('complete');
});

it('refuses content packages to a role that does not reach every model and language', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    $role = jsonText(operation($paths, $content->session, 'roles.create', [
        'name' => 'News builder',
        'permissions' => ['schema.manage', 'content.manage', 'media.manage'],
        'scope' => ['models' => [['modelId' => $content->newsModel, 'actions' => ['read', 'create', 'edit']]], 'locales' => null],
    ]), 'role.id');
    createUser($paths, $role, 'builder@example.com');
    $builder = signIn($paths, 'builder@example.com');
    $file = packageExport($paths, $content->session, ['type' => 'content']);

    expect(packageRefusal(operation($paths, $builder, 'packages.create', ['type' => 'content'])))->toBe([403, 'forbidden'])
        ->and(packageRefusal(operation($paths, $builder, 'packages.inspect', ['file' => $file])))->toBe([403, 'forbidden'])
        ->and(packageRefusal(operation($paths, $builder, 'packages.delete', ['file' => $file])))->toBe([403, 'forbidden'])
        ->and(json(packageDownload($paths, $file, $builder), 'reason'))->toBe('forbidden')
        ->and(packageRefusal(packageUpload($paths, $builder, (string) file_get_contents($paths->storage('packages/' . $file)))[1]))->toBe([403, 'forbidden'])
        ->and(packageListed($paths, $builder))->toBe([])
        ->and(packageListed($paths, $content->session))->toBe([$file])
        ->and(packageAt(packageRun($paths, $builder, packageJob(operation($paths, $builder, 'packages.create', ['type' => 'project']))), 'state'))->toBe('done');
});

it('lets a role with only schema.manage upload packages, but not media', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    $role = jsonText(operation($paths, $content->session, 'roles.create', [
        'name' => 'Structure only',
        'permissions' => ['schema.manage'],
        'scope' => ['models' => null, 'locales' => null],
    ]), 'role.id');
    createUser($paths, $role, 'structure@example.com');
    $structure = signIn($paths, 'structure@example.com');
    $file = packageExport($paths, $content->session, ['type' => 'project']);
    [, $uploaded] = packageUpload($paths, $structure, (string) file_get_contents($paths->storage('packages/' . $file)));

    expect(json($uploaded, 'package.type'))->toBe('project')
        ->and(MediaFiles::send($paths, $structure, 'POST', '/api/admin/uploads', json: ['name' => 'a.png', 'size' => 10])->getStatusCode())->toBe(403);
});

it('leaves packages to admins and developers, downloaded from the panel only', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    createUser($paths, Role::Editor, 'editor@example.com');
    $editor = signIn($paths, 'editor@example.com');
    $token = jsonText(operation($paths, $content->session, 'tokens.create', ['name' => 'Agent', 'role' => 'admin', 'readOnly' => false]), 'secret');
    $file = packageExport($paths, $content->session, ['type' => 'complete']);

    foreach (['packages.list' => [], 'packages.create' => ['type' => 'project'], 'packages.inspect' => ['file' => $file], 'packages.delete' => ['file' => $file]] as $name => $input) {
        expect(operation($paths, $editor, $name, $input)->getStatusCode())->toBe(403);
    }

    expect(packageDownload($paths, $file, $editor)->getStatusCode())->toBe(403)
        ->and(json(packageDownload($paths, $file, token: $token), 'reason'))->toBe('sessions_only')
        ->and(packageDownload($paths, $file, $content->session)->getStatusCode())->toBe(200)
        ->and(MediaFiles::send($paths, $editor, 'POST', '/api/admin/uploads', json: ['name' => 'p.zip', 'size' => 10, 'purpose' => 'package'])->getStatusCode())->toBe(403)
        ->and(array_column((array) json(operation($paths, $content->session, 'operations.list'), 'entries'), 'operation'))->toContain('packages.download');
});

it('takes a package uploaded in chunks, as large as packages are, and refuses what is not one', function (): void {
    [$content, $copy] = packageInstallations();
    $file = packageExport($content->paths, $content->session, ['type' => 'content']);
    $bytes = (string) file_get_contents($content->paths->storage('packages/' . $file));
    $start = static fn(string $name, int $size): Response => MediaFiles::send($copy, $content->session, 'POST', '/api/admin/uploads', json: ['name' => $name, 'size' => $size, 'purpose' => 'package']);

    $large = $start('large.zip', 1_000_000_000);
    $id = jsonText($start('package.zip', strlen($bytes)), 'upload.id');
    MediaFiles::chunk($copy, $content->session, $id, 0, $bytes);
    $uploaded = operation($copy, $content->session, 'packages.upload', ['upload' => $id]);
    $junk = jsonText($start('junk.zip', 9), 'upload.id');
    MediaFiles::chunk($copy, $content->session, $junk, 0, 'not a zip');

    expect($large->getStatusCode())->toBe(200)
        ->and(json($uploaded, 'package'))->toMatchArray(['type' => 'content', 'source' => 'upload', 'bytes' => strlen($bytes)])
        ->and(packageAt(packageInspect($copy, $content->session, jsonText($uploaded, 'package.file')), 'state'))->toBe('checked')
        ->and(json(operation($copy, $content->session, 'packages.upload', ['upload' => $junk]), 'reason'))->toBe('package_invalid');
});

it('resumes an export after a failed batch, and keeps the last error of an export that cannot go on', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;

    for ($index = 0; $index < 250; $index++) {
        testContainer($paths)->records()->create(
            testContainer($paths)->liveSchema()->load()->model($content->categoryModel) ?? throw new LogicException(),
            testContainer($paths)->liveSchema()->load(),
            [$content->fields['name'] => "Category {$index}"],
            null,
            'admin',
        );
    }

    $job = packageJob(operation($paths, $content->session, 'packages.create', ['type' => 'content']));
    $job = packageJob(operation($paths, $content->session, 'packages.run', ['id' => packageAt($job, 'id')]));
    file_put_contents($paths->storage('packages/work/' . packageText($job, 'id') . '.zip'), 'bytes of a batch that never saved', FILE_APPEND);
    file_put_contents($paths->storage('packages/work/' . packageText($job, 'id') . '.records0'), "{\"half\":", FILE_APPEND);
    $done = packageRun($paths, $content->session, $job);
    $file = packageText($done, 'report.package.file');

    expect(packageAt($done, 'state'))->toBe('done')
        ->and(packageLines(packageEntries($paths, $file), 'content/records/category.jsonl'))->toHaveCount(252)
        ->and(packageAt(packageInspect($paths, $content->session, $file), 'state'))->toBe('checked')
        ->and(glob($paths->storage('packages/work/*')))->toBe([]);

    $job = packageJob(operation($paths, $content->session, 'packages.create', ['type' => 'content']));
    $job = packageJob(operation($paths, $content->session, 'packages.run', ['id' => packageAt($job, 'id')]));
    file_put_contents($paths->storage('packages/work/' . packageText($job, 'id') . '.zip'), 'short');
    $failed = packageJob(operation($paths, $content->session, 'packages.run', ['id' => packageAt($job, 'id')]));

    expect([packageAt($failed, 'state'), packageAt($failed, 'error')])->toBe(['converting', 'write_failed'])
        ->and(json(operation($paths, $content->session, 'backups.create'), 'reason'))->toBe('backup_running')
        ->and(packageAt(packageJob(operation($paths, $content->session, 'packages.cancel', ['id' => packageAt($job, 'id')])), 'state'))->toBe('cancelled')
        ->and(glob($paths->storage('packages/work/*')))->toBe([]);
});

it('keeps as many packages as backups, never one being inspected, and refuses to delete one in use', function (): void {
    [$content] = packageInstallations();
    $paths = $content->paths;
    operation($paths, $content->session, 'project.settings.update', ['keepBackups' => 2]);
    $first = packageExport($paths, $content->session, ['type' => 'project']);
    $inspected = packageInspect($paths, $content->session, $first);

    packageExport($paths, $content->session, ['type' => 'project']);
    packageExport($paths, $content->session, ['type' => 'project']);
    $files = array_column((array) json(operation($paths, $content->session, 'packages.list'), 'packages'), 'file');

    expect($files)->toHaveCount(3)
        ->and($files)->toContain($first)
        ->and(json(operation($paths, $content->session, 'packages.delete', ['file' => $first]), 'reason'))->toBe('in_use');

    operation($paths, $content->session, 'packages.cancel', ['id' => packageAt($inspected, 'id')]);

    expect(json(operation($paths, $content->session, 'packages.delete', ['file' => $first]), 'deleted'))->toBe($first)
        ->and(json(operation($paths, $content->session, 'packages.list'), 'packages'))->toHaveCount(2);
});

it('keeps an import that cannot go on as its error, and resumes it from where it stopped', function (): void {
    [$content, $copy, $ids] = packageInstallations();
    $file = packageExport($content->paths, $content->session, ['type' => 'content']);
    packageCopy($content->paths, $copy, $file);
    $jobs = testContainer($copy)->jobs();
    $conversion = $jobs->create(FieldConversionJob::KIND, $content->categoryModel, JobState::Converting, [], 0, 'admin') ?? throw new LogicException();

    $stopped = packageImport($copy, $content->session, packageInspect($copy, $content->session, $file));

    expect([packageAt($stopped, 'state'), packageAt($stopped, 'error')])->toBe(['converting', 'converting'])
        ->and(packageAt($stopped, 'report.result.content.assets'))->toBe(['created' => 1])
        ->and(testContainer($copy)->records()->find($ids['category']))->toBeNull();

    $jobs->save($conversion->withState(JobState::Cancelled));
    $done = packageRun($copy, $content->session, [...$stopped, 'error' => null]);

    expect(packageAt($done, 'state'))->toBe('done')
        ->and(packageAt($done, 'report.result.content.records.category'))->toBe(['created' => 1, 'updated' => 1, 'unchanged' => 0])
        ->and(testContainer($copy)->assets()->count())->toBe(1);
});

it('imports records that still hold values of fields deleted since, as they were', function (): void {
    [$content, $copy, $ids] = packageInstallations();
    $paths = $content->paths;
    $old = $content->addField($content->categoryModel, ['apiKey' => 'old', 'type' => 'text', 'label' => 'Old']);
    operation($paths, $content->session, 'records.update', ['id' => $ids['category'], 'version' => versionOf($paths, $ids['category']), 'values' => ['old' => 'Kept']]);
    expect(operation($paths, $content->session, 'fields.delete', ['modelId' => $content->categoryModel, 'id' => $old])->getStatusCode())->toBe(200);
    $file = packageExport($paths, $content->session, ['type' => 'content']);
    packageCopy($paths, $copy, $file);

    $inspected = packageInspect($copy, $content->session, $file);
    $done = packageImport($copy, $content->session, $inspected);

    expect(packageAt($inspected, 'report.preview.content.models.0.missingFields'))->toBe([])
        ->and(packageAt($done, 'state'))->toBe('done')
        ->and(testContainer($copy)->records()->find($ids['category'])?->draft[$old] ?? null)->toBe('Kept');
});

/**
 * `$entries` with the manifest's sizes and checksums made again, as a
 * package written so would carry them.
 *
 * @param  array<string, string>  $entries
 * @return array<string, string>
 */
function packageResigned(array $entries): array
{
    $manifest = packageManifest($entries);
    $manifest['files'] = array_map(static fn(mixed $listed): array => [
        'path' => packageText($listed, 'path'),
        'size' => strlen($entries[packageText($listed, 'path')]),
        'sha256' => hash('sha256', $entries[packageText($listed, 'path')]),
    ], (array) $manifest['files']);

    return ['manifest.json' => (string) json_encode($manifest)] + $entries;
}

it('ends the batch that writes the project\'s files, so a later failure resumes with the content', function (): void {
    [$content, $copy, $ids] = packageInstallations();
    $paths = $content->paths;
    operation($paths, $content->session, 'models.update', ['id' => $content->pageModel, 'label' => 'Front page']);
    $file = packageExport($paths, $content->session, ['type' => 'complete']);
    packageCopy($paths, $copy, $file);
    $jobs = testContainer($copy)->jobs();
    $conversion = $jobs->create(FieldConversionJob::KIND, $content->categoryModel, JobState::Converting, [], 0, 'admin') ?? throw new LogicException();

    $confirmed = packageJob(packageConfirm($copy, $content->session, packageInspect($copy, $content->session, $file)));
    $projectBatch = packageJob(operation($copy, $content->session, 'packages.run', ['id' => packageAt($confirmed, 'id')]));
    $stopped = packageRun($copy, $content->session, $projectBatch);

    expect(packageAt($projectBatch, 'report.stage'))->toBe('folders')
        ->and(packageAt($projectBatch, 'report.result.project.files'))->toBe(['added' => [], 'changed' => ['models/home.json'], 'removed' => []])
        ->and(json(operation($copy, $content->session, 'schema.changes'), 'inSync'))->toBeFalse()
        ->and([packageAt($stopped, 'state'), packageAt($stopped, 'error')])->toBe(['converting', 'converting']);

    $jobs->save($conversion->withState(JobState::Cancelled));
    $done = packageRun($copy, $content->session, [...$stopped, 'error' => null]);

    expect(packageAt($done, 'state'))->toBe('done')
        ->and(packageAt($done, 'report.result.project.files'))->toBe(['added' => [], 'changed' => ['models/home.json'], 'removed' => []])
        ->and(testContainer($copy)->records()->find($ids['category']))->not->toBeNull();
});

it('replaces a singleton\'s record here with the package\'s, whatever their IDs', function (): void {
    [$content, $copy] = packageInstallations();
    $theirs = $content->record($content->pageModel, ['heading' => ['ca' => 'Inici', 'en' => 'Home']]);
    $ours = jsonText(operation($copy, $content->session, 'records.create', ['modelId' => $content->pageModel, 'values' => ['heading' => ['ca' => 'Local']]]), 'record.id');
    $file = packageExport($content->paths, $content->session, ['type' => 'content']);
    packageCopy($content->paths, $copy, $file);

    $inspected = packageInspect($copy, $content->session, $file);
    $done = packageImport($copy, $content->session, $inspected);
    $records = testContainer($copy)->records();

    expect(packageAt($inspected, 'report.preview.content.models.1'))->toMatchArray(['apiKey' => 'home', 'new' => 0, 'updated' => 1, 'replacesSingleton' => true])
        ->and(packageAt($done, 'report.result.content.records.home'))->toBe(['created' => 0, 'updated' => 1, 'unchanged' => 0])
        ->and($records->countForModel($content->pageModel))->toBe(1)
        ->and($records->find($ours))->toBeNull()
        ->and($records->find($theirs))->not->toBeNull();
});

it('refuses a record line filed under another model, and an origin that is not an installation', function (): void {
    [$content, $copy] = packageInstallations();
    $file = packageExport($content->paths, $content->session, ['type' => 'content']);

    packageCopy($content->paths, $copy, $file);
    packageRewrite($copy, $file, static fn(array $entries): array => packageResigned([
        'content/records/category.jsonl' => str_replace($content->categoryModel, $content->newsModel, $entries['content/records/category.jsonl']),
    ] + $entries));
    $moved = packageInspect($copy, $content->session, $file);

    packageCopy($content->paths, $copy, $file);
    packageRewrite($copy, $file, static fn(array $entries): array => ['manifest.json' => (string) json_encode([...packageManifest($entries), 'origin' => ['installationId' => 'elsewhere', 'name' => 'X', 'environment' => 'production']])] + $entries);
    $origin = packageInspect($copy, $content->session, $file);

    expect([packageAt($moved, 'state'), packageAt($moved, 'error')])->toBe(['failed', 'package_invalid'])
        ->and(packageAt($origin, 'error'))->toBe('package_invalid');
});

it('records people and secrets when they are written, and skips accounts and tokens whose role is not here', function (): void {
    [$content, $copy] = packageInstallations();
    $paths = $content->paths;
    $reviewers = jsonText(operation($paths, $content->session, 'roles.create', ['name' => 'Reviewers', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    createUser($paths, $reviewers, 'reviewer@example.com');
    operation($paths, $content->session, 'tokens.create', ['name' => 'Reviewer bot', 'role' => $reviewers, 'readOnly' => false]);
    $file = packageExport($paths, $content->session, ['type' => 'complete', 'users' => true, 'secrets' => true, 'password' => PACKAGE_PASSWORD]);
    packageCopy($paths, $copy, $file);

    $secretsOnly = packageJob(packageConfirm($copy, $content->session, packageInspect($copy, $content->session, $file), ['parts' => ['secrets', 'content'], 'password' => PACKAGE_PASSWORD]));
    operation($copy, $content->session, 'packages.cancel', ['id' => packageAt($secretsOnly, 'id')]);
    $again = packageConfirm($copy, $content->session, packageInspect($copy, $content->session, $file), ['parts' => ['secrets'], 'password' => PACKAGE_PASSWORD]);
    $people = packageImport($copy, $content->session, packageInspect($copy, $content->session, $file), ['parts' => ['people'], 'password' => PACKAGE_PASSWORD]);
    $connection = testContainer($copy)->connection();

    expect(packageAt($secretsOnly, 'report.result.secrets.skipped'))->toBe([['name' => 'Reviewer bot', 'reason' => 'role_missing']])
        ->and(packageRefusal($again))->toBe([409, 'package_imported'])
        ->and(array_column($connection->fetchAll('SELECT parts FROM ' . $connection->table('package_imports') . ' ORDER BY imported_at, id'), 'parts'))->toBe(['secrets', 'people'])
        ->and(packageAt($people, 'report.result.people.users.created'))->toBe(1)
        ->and(testContainer($copy)->users()->findByEmail('reviewer@example.com'))->not->toBeNull();
});

it('keeps uploaded packages out of the number kept, until an admin deletes them', function (): void {
    [$content, $copy] = packageInstallations();
    $file = packageExport($content->paths, $content->session, ['type' => 'project']);
    $bytes = (string) file_get_contents($content->paths->storage('packages/' . $file));
    $id = jsonText(MediaFiles::send($copy, $content->session, 'POST', '/api/admin/uploads', json: ['name' => 'p.zip', 'size' => strlen($bytes), 'purpose' => 'package']), 'upload.id');
    MediaFiles::chunk($copy, $content->session, $id, 0, $bytes);
    $uploaded = jsonText(operation($copy, $content->session, 'packages.upload', ['upload' => $id]), 'package.file');
    operation($copy, $content->session, 'project.settings.update', ['keepBackups' => 1]);

    packageExport($copy, $content->session, ['type' => 'project']);
    packageExport($copy, $content->session, ['type' => 'project']);
    $listed = (array) json(operation($copy, $content->session, 'packages.list'), 'packages');

    expect(array_column($listed, 'source'))->toBe(['export', 'upload'])
        ->and(array_column($listed, 'file'))->toContain($uploaded);
});
