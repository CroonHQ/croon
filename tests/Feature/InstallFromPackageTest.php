<?php

declare(strict_types=1);

use Croon\Auth\Authenticator;
use Croon\Auth\LoginThrottle;
use Croon\Container;
use Croon\Install\InstallPasswordThrottle;
use Croon\Install\PendingInstallation;
use Croon\Jobs\FieldConversionJob;
use Croon\Jobs\JobState;
use Croon\Packages\PackageImports;
use Croon\Packages\PackageManifest;
use Croon\Paths;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Croon\Webhooks\PayloadFormat;
use Croon\Webhooks\Webhook;
use Croon\Webhooks\WebhookEvent;
use Symfony\Component\HttpFoundation\Response;

const RESTORE_PASSWORD = 'a long package password';

/**
 * A development installation with records, an image in a folder, an
 * editor, and a webhook, exported as a complete package: the path of the
 * ZIP and what the tests look for.
 *
 * @param  array<string, mixed>  $export  `packages.create` input besides the type
 * @return array{ContentFixture, string, array{record: string, photo: string}}
 */
function restoreSource(array $export = []): array
{
    $content = ContentFixture::create();
    $paths = $content->paths;
    $record = $content->record($content->categoryModel, ['name' => 'Travel']);
    $folder = jsonText(operation($paths, $content->session, 'assetFolders.create', ['name' => 'Covers']), 'folder.id');
    $photo = MediaFiles::asset($paths, $content->session, 'Cover Photo.jpg', MediaFiles::jpeg());
    operation($paths, $content->session, 'assets.move', ['ids' => [$photo], 'folder' => $folder]);
    createUser($paths, Role::Editor, 'editor@example.com');
    $now = gmdate('Y-m-d H:i:s');
    testContainer($paths)->webhooks()->save(new Webhook('019a8b7c-0000-7000-8000-0000000000aa', 'Build', 'https://hooks.example.com/build/secret-key', 'https://hooks.example.com/…', [WebhookEvent::RecordPublished], [], PayloadFormat::Json, 'signing-secret', true, [], false, true, 5, $now, $now), 'admin');

    return [$content, restoreExport($content, ['type' => 'complete', ...$export]), ['record' => $record, 'photo' => $photo]];
}

/**
 * Exports a package and returns the path of its ZIP.
 *
 * @param  array<string, mixed>  $input
 */
function restoreExport(ContentFixture $content, array $input): string
{
    $answer = operation($content->paths, $content->session, 'packages.create', ['password' => RESTORE_PASSWORD, 'release' => false, ...$input]);

    for ($batch = 0; in_array(json($answer, 'job.state'), ['checking', 'converting'], true); $batch++) {
        $answer = $batch < 500 ? operation($content->paths, $content->session, 'packages.run', ['id' => json($answer, 'job.id')]) : throw new LogicException('The export did not end.');
    }

    return $content->paths->storage('packages/' . jsonText($answer, 'job.report.package.file'));
}

/**
 * A fresh upload of Croon with `$zip` uploaded by FTP into `storage/packages/` as `$name`.
 */
function restoreTarget(string $zip, string $name = 'revista.zip'): Paths
{
    $paths = TemporaryInstallation::create();
    mkdir($paths->storage('packages'));
    copy($zip, $paths->storage('packages/' . $name));

    return $paths;
}

/**
 * Submits the installer's form, starting from package `$package` with its password.
 *
 * @param  array<string, mixed>  $overrides
 */
function restoreInstall(Paths $paths, ?string $package = 'revista.zip', array $overrides = []): Response
{
    return request('POST', '/api/install', $paths->root, json: json_encode(array_replace_recursive([
        'environment' => 'production',
        'schemaEditing' => 'locked',
        'database' => ['driver' => 'sqlite', 'prefix' => 'croon_'],
        'admin' => ['name' => 'Grace Hopper', 'email' => 'grace@example.com', 'password' => TEST_PASSWORD],
        'package' => $package,
        'packagePassword' => RESTORE_PASSWORD,
    ], $overrides), JSON_THROW_ON_ERROR));
}

/**
 * Lists the packages with a package password.
 */
function restoreList(Paths $paths, string $password): Response
{
    return request('POST', '/api/install/packages', $paths->root, json: json_encode(['password' => $password], JSON_THROW_ON_ERROR));
}

/**
 * The panel session a response opened.
 */
function restoreSession(Response $response): string
{
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getName() === Authenticator::SESSION_COOKIE) {
            return (string) $cookie->getValue();
        }
    }

    throw new LogicException('No session: ' . $response->getContent());
}

/**
 * Calls `/api/install/restore` (`status` with GET, any other action with POST).
 *
 * @param  array<string, mixed>  $input
 */
function restoreCall(Paths $paths, ?string $session, string $action = 'status', array $input = []): Response
{
    return $action === 'status'
        ? request('GET', '/api/install/restore', $paths->root, cookies: $session === null ? [] : [Authenticator::SESSION_COOKIE => $session])
        : request('POST', '/api/install/restore/' . $action, $paths->root, json: json_encode((object) $input, JSON_THROW_ON_ERROR), cookies: $session === null ? [] : [Authenticator::SESSION_COOKIE => $session]);
}

/**
 * Runs the restore batch by batch while it runs without an error, as the
 * installer page does, and returns the last answer.
 */
function restoreRun(Paths $paths, string $session): Response
{
    for ($batch = 0; $batch < 500; $batch++) {
        $answer = restoreCall($paths, $session, 'run');

        if ($answer->getStatusCode() !== 200 || ! in_array(json($answer, 'job.state'), ['checking', 'converting'], true) || json($answer, 'job.error') !== null) {
            return $answer;
        }
    }

    throw new LogicException('The restore did not stop running.');
}

/**
 * The services of the installation being restored, on its pending settings.
 */
function restoreServices(Paths $paths): Container
{
    return testContainer($paths)->restoring((new PendingInstallation($paths))->read());
}

/**
 * Writes the ZIP at `$path` again with `$change` applied to its entries, stored, as Croon writes them.
 *
 * @param  callable(array<string, string>): array<string, string>  $change
 */
function restoreRewrite(string $path, callable $change): void
{
    $zip = new ZipArchive();
    $zip->open($path);
    $entries = [];

    for ($index = 0; $index < $zip->numFiles; $index++) {
        $entries[(string) $zip->getNameIndex($index)] = (string) $zip->getFromIndex($index);
    }

    $zip->close();
    unlink($path);
    $zip->open($path, ZipArchive::CREATE);

    foreach ($change($entries) as $name => $contents) {
        $zip->addFromString($name, $contents);
        $zip->setCompressionName($name, ZipArchive::CM_STORE);
    }

    $zip->close();
}

it('lists the packages uploaded by FTP for their password, with what they hold and why one cannot be installed from', function (): void {
    [$content, $zip] = restoreSource();
    $paths = restoreTarget($zip);
    copy($zip, $paths->storage('packages/needs-more.zip'));
    restoreRewrite($paths->storage('packages/needs-more.zip'), static function (array $entries): array {
        $manifest = (array) json_decode($entries[PackageManifest::FILE], true, 64, JSON_THROW_ON_ERROR);

        return [PackageManifest::FILE => (string) json_encode(['requirements' => ['php' => '8.3.0', 'extensions' => ['dom', 'croon_missing_extension']]] + $manifest)] + $entries;
    });
    file_put_contents($paths->storage('packages/notes.zip'), 'not a zip');
    copy(restoreExport($content, ['type' => 'project']), $paths->storage('packages/structure.zip'));
    copy(restoreExport($content, ['type' => 'complete', 'password' => 'another long password']), $paths->storage('packages/theirs.zip'));
    // Uploaded beside Croon instead of into the packages folder.
    rename($paths->storage('packages/needs-more.zip'), $paths->root . '/NEEDS-MORE.ZIP');
    file_put_contents($paths->root . '/photos.zip', 'not a package');
    // Uploaded again beside Croon, under a name the folder holds already.
    copy($zip, $paths->root . '/structure.zip');

    $status = body(request('GET', '/api/install', $paths->root));
    $wrong = restoreList($paths, 'not the password');
    $packages = json(restoreList($paths, RESTORE_PASSWORD), 'packages');
    $byFile = array_column(is_array($packages) ? $packages : [], null, 'file');

    expect($status['packageCount'])->toBe(6)
        ->and(glob($paths->storage('packages/structure-*.zip')))->toHaveCount(1)
        ->and(is_file($paths->root . '/structure.zip'))->toBeFalse()
        ->and($status)->not->toHaveKey('packages')
        ->and(is_file($paths->storage('packages/NEEDS-MORE.ZIP')))->toBeTrue()
        ->and(is_file($paths->root . '/photos.zip'))->toBeTrue()
        ->and([$wrong->getStatusCode(), json($wrong, 'errors')])->toBe([422, ['packagePassword' => 'invalid']])
        ->and(json(restoreInstall($paths, overrides: ['packagePassword' => 'not the password']), 'errors'))->toBe(['packagePassword' => 'invalid'])
        ->and(json(restoreInstall($paths, overrides: ['packagePassword' => '']), 'errors'))->toBe(['packagePassword' => 'required'])
        ->and(json(restoreInstall($paths, "revista.zip\0.txt"), 'errors'))->toBe(['package' => 'invalid'])
        ->and(count($byFile))->toBe(6)
        ->and(packageOf($byFile, 'revista.zip', 'refusal'))->toBeNull()
        ->and(packageOf($byFile, 'revista.zip', 'package.type'))->toBe('complete')
        ->and(packageOf($byFile, 'revista.zip', 'package.sealed'))->toBeFalse()
        ->and(packageOf($byFile, 'revista.zip', 'package.release'))->toBeNull()
        ->and(packageOf($byFile, 'revista.zip', 'package.counts'))->toMatchArray(['records' => 1, 'assets' => 1, 'folders' => 1])
        ->and(packageOf($byFile, 'revista.zip', 'package.requirements.php'))->toBe('8.3.0')
        ->and(packageOf($byFile, 'NEEDS-MORE.ZIP', 'refusal'))->toBe(['reason' => 'requirements', 'details' => ['php' => '8.3.0', 'extensions' => ['croon_missing_extension']]])
        ->and(packageOf($byFile, 'notes.zip', 'refusal.reason'))->toBe('package_invalid')
        ->and(packageOf($byFile, 'structure.zip', 'refusal.reason'))->toBe('not_complete')
        // What another password's package holds is never shown.
        ->and($byFile['theirs.zip'] ?? null)->toMatchArray(['package' => null, 'refusal' => ['reason' => 'package_locked', 'details' => []]])
        ->and(json(restoreInstall($paths, 'theirs.zip'), 'errors'))->toBe(['packagePassword' => 'invalid'])
        ->and(json(restoreInstall($paths, 'structure.zip'), 'errors'))->toBe(['package' => 'not_complete'])
        ->and(json(restoreInstall($paths, 'missing.zip'), 'errors'))->toBe(['package' => 'not_found'])
        ->and(json(restoreInstall($paths, '../revista.zip'), 'errors'))->toBe(['package' => 'not_found'])
        ->and(is_file($paths->storage('database.sqlite')))->toBeFalse();
});

it('refuses a complete package made without a password', function (): void {
    [, $zip] = restoreSource();
    $paths = restoreTarget($zip);
    restoreRewrite($paths->storage('packages/revista.zip'), static function (array $entries): array {
        $manifest = (array) json_decode($entries[PackageManifest::FILE], true, 64, JSON_THROW_ON_ERROR);

        return [PackageManifest::FILE => (string) json_encode(['encryption' => null] + $manifest)] + $entries;
    });

    $listed = restoreList($paths, RESTORE_PASSWORD);

    expect(packageOf(array_column((array) json($listed, 'packages'), null, 'file'), 'revista.zip', 'refusal.reason'))->toBe('package_unprotected')
        ->and(json(restoreInstall($paths), 'errors'))->toBe(['package' => 'package_unprotected']);
});

/**
 * The value at a dot path of the listed package `$file`.
 *
 * @param  array<mixed>  $byFile
 */
function packageOf(array $byFile, string $file, string $path): mixed
{
    $value = $byFile[$file] ?? null;

    foreach (explode('.', $path) as $segment) {
        $value = is_array($value) ? $value[$segment] ?? null : null;
    }

    return $value;
}

it('installs from a complete package: the schema applied, the settings, folders, assets with their files, and records', function (): void {
    [$content, $zip, $ids] = restoreSource();
    $paths = restoreTarget($zip);

    $installed = restoreInstall($paths);
    $session = restoreSession($installed);

    expect($installed->getStatusCode())->toBe(201)
        ->and(json($installed, 'restoring'))->toBeTrue()
        ->and(json($installed, 'job.state'))->toBe('checking')
        // Not installed until the package is restored.
        ->and(is_file($paths->config()))->toBeFalse()
        ->and(is_file($paths->storage(PendingInstallation::FILE)))->toBeTrue()
        ->and(json(request('GET', '/api/install', $paths->root), 'restoring'))->toBeTrue()
        ->and(request('GET', '/admin/', $paths->root)->getStatusCode())->toBe(302);

    $checked = restoreRun($paths, $session);
    $confirmed = restoreCall($paths, $session, 'confirm');
    $done = restoreRun($paths, $session);
    $restored = testContainer($paths);
    $package = (array) json_decode((string) file_get_contents($zip . '.json'), true, 8, JSON_THROW_ON_ERROR);
    $asset = $restored->assets()->find($ids['photo']);

    expect(json($checked, 'job.state'))->toBe('checked')
        ->and(json($confirmed, 'job.state'))->toBe('converting')
        ->and(json($confirmed, 'job.report.parts'))->toBe(['project', 'content'])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'installed'))->toBeTrue()
        ->and(json($done, 'job.report.result.project.schema'))->toMatchArray(['models' => 3])
        ->and(json($done, 'job.report.result.content.records.category'))->toBe(['created' => 1, 'updated' => 0, 'unchanged' => 0])
        ->and(is_file($paths->config()))->toBeTrue()
        ->and(is_file($paths->storage(PendingInstallation::FILE)))->toBeFalse()
        ->and($restored->config()->environment->value)->toBe('production')
        ->and($restored->config()->schemaEditing->value)->toBe('locked')
        ->and($restored->liveSchema()->load()->hash())->toBe(testContainer($content->paths)->liveSchema()->load()->hash())
        ->and($restored->records()->find($ids['record'])?->draft)->toBe(testContainer($content->paths)->records()->find($ids['record'])?->draft)
        ->and($asset?->name)->toBe(testContainer($content->paths)->assets()->find($ids['photo'])?->name)
        ->and($asset?->folderId)->not->toBeNull()
        ->and(glob($paths->media($ids['photo'] . '/r*/*.jpg')))->toHaveCount(1)
        ->and(array_column((new PackageImports($restored->connection()))->of(is_string($package['packageId'] ?? null) ? $package['packageId'] : ''), 'parts'))->toBe([['project', 'content']])
        ->and(json(operation($paths, $session, 'schema.status'), 'inSync'))->toBeTrue()
        ->and(request('GET', '/api/install', $paths->root)->getStatusCode())->toBe(409)
        ->and(restoreCall($paths, $session, 'run')->getStatusCode())->toBe(409);
});

it('restores people and secrets with the package\'s password, keeps the installer\'s account, and skips them without it', function (): void {
    [, $zip] = restoreSource(['users' => true, 'secrets' => true, 'password' => RESTORE_PASSWORD]);
    $paths = restoreTarget($zip);
    $collision = ['admin' => ['email' => 'ada@example.com', 'password' => 'the installer password']];

    $wrong = restoreInstall($paths, overrides: [...$collision, 'packagePassword' => 'not the password']);

    expect([$wrong->getStatusCode(), json($wrong, 'errors')])->toBe([422, ['packagePassword' => 'invalid']])
        ->and(is_file($paths->storage(PendingInstallation::FILE)))->toBeFalse()
        ->and(is_file($paths->storage('database.sqlite')))->toBeFalse();

    $session = restoreSession(restoreInstall($paths, overrides: [...$collision, 'packagePassword' => RESTORE_PASSWORD]));
    restoreRun($paths, $session);
    $wrongAtConfirmation = restoreCall($paths, $session, 'confirm', ['password' => 'not the password']);
    $confirmed = restoreCall($paths, $session, 'confirm', ['password' => RESTORE_PASSWORD]);
    $done = restoreRun($paths, $session);
    $restored = testContainer($paths);

    expect([$wrongAtConfirmation->getStatusCode(), json($wrongAtConfirmation, 'reason')])->toBe([409, 'package_password'])
        ->and(json($confirmed, 'job.report.parts'))->toBe(['project', 'content', 'people', 'secrets'])
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.result.people.users'))->toBe(['created' => 1, 'updated' => 0, 'skipped' => [['email' => 'ada@example.com', 'reason' => 'current_account']]])
        ->and($restored->users()->findByCredentials('ada@example.com', 'the installer password')?->name)->toBe('Grace Hopper')
        ->and($restored->users()->findByCredentials('editor@example.com', TEST_PASSWORD))->not->toBeNull()
        // Croon Community lets in the administrator the installer created, whatever people came with the package.
        ->and($restored->signInLimit()->soleAdministrator()?->name)->toBe('Grace Hopper')
        ->and($restored->webhooks()->all()[0] ?? null)->toMatchObject(['url' => 'https://hooks.example.com/build/secret-key', 'secret' => 'signing-secret'])
        // The restored webhook still points at the source's address: the restore queues nothing for it.
        ->and($restored->connection()->fetchValue('SELECT COUNT(*) FROM ' . $restored->connection()->table('webhook_deliveries')))->toEqual(0);

    $withoutPassword = restoreTarget($zip);
    $session = restoreSession(restoreInstall($withoutPassword));
    restoreRun($withoutPassword, $session);
    $confirmed = restoreCall($withoutPassword, $session, 'confirm');
    restoreRun($withoutPassword, $session);

    expect(json($confirmed, 'job.report.parts'))->toBe(['project', 'content'])
        ->and(testContainer($withoutPassword)->users()->findByEmail('editor@example.com'))->toBeNull()
        ->and(testContainer($withoutPassword)->webhooks()->all())->toBe([]);
});

it('keeps a batch that cannot go on as its error, and resumes it after a reload or in another browser', function (): void {
    [$content, $zip, $ids] = restoreSource();
    $paths = restoreTarget($zip);
    $session = restoreSession(restoreInstall($paths));
    restoreRun($paths, $session);
    restoreCall($paths, $session, 'confirm');
    $jobs = restoreServices($paths)->jobs();
    $conversion = $jobs->create(FieldConversionJob::KIND, $content->categoryModel, JobState::Converting, [], 0, 'admin') ?? throw new LogicException();

    $stopped = restoreRun($paths, $session);

    expect([json($stopped, 'job.state'), json($stopped, 'job.error')])->toBe(['converting', 'converting'])
        ->and(is_file($paths->config()))->toBeFalse();

    $jobs->save($conversion->withState(JobState::Cancelled));
    $wrong = restoreCall($paths, null, 'sign-in', ['email' => 'grace@example.com', 'password' => 'not the password']);
    $signedIn = restoreCall($paths, null, 'sign-in', ['email' => 'grace@example.com', 'password' => TEST_PASSWORD]);
    $again = restoreSession($signedIn);
    $done = restoreRun($paths, $again);

    expect($wrong->getStatusCode())->toBe(401)
        ->and(json($signedIn, 'job.error'))->toBe('converting')
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(testContainer($paths)->records()->find($ids['record']))->not->toBeNull();
});

it('lets only the administrator it created go on, and never installs again while it restores', function (): void {
    [, $zip] = restoreSource(['users' => true, 'password' => RESTORE_PASSWORD]);
    $paths = restoreTarget($zip);
    $session = restoreSession(restoreInstall($paths, overrides: ['packagePassword' => RESTORE_PASSWORD]));
    restoreRun($paths, $session);
    restoreCall($paths, $session, 'confirm', ['password' => RESTORE_PASSWORD]);

    $again = request('POST', '/api/install', $paths->root, json: json_encode([
        'environment' => 'production',
        'database' => ['driver' => 'sqlite', 'prefix' => 'other_'],
        'admin' => ['name' => 'Mallory', 'email' => 'mallory@example.com', 'password' => TEST_PASSWORD],
    ], JSON_THROW_ON_ERROR));
    // The package's own administrator was restored, with the password they had there.
    $restoredAdmin = restoreCall($paths, null, 'sign-in', ['email' => 'ada@example.com', 'password' => TEST_PASSWORD]);

    expect([$again->getStatusCode(), json($again, 'reason')])->toBe([409, 'restore_pending'])
        ->and(restoreCall($paths, null)->getStatusCode())->toBe(401)
        ->and(restoreCall($paths, 'not a session', 'finish')->getStatusCode())->toBe(401)
        ->and($restoredAdmin->getStatusCode())->toBe(401)
        ->and(request('POST', '/api/auth/login', $paths->root, json: json_encode(['email' => 'grace@example.com', 'password' => TEST_PASSWORD], JSON_THROW_ON_ERROR))->getStatusCode())->toBe(503)
        ->and(is_file($paths->config()))->toBeFalse();
});

it('refuses a damaged package after checking it, then installs from another or without one', function (): void {
    [, $zip] = restoreSource();
    $paths = restoreTarget($zip, 'damaged.zip');
    copy($zip, $paths->storage('packages/revista.zip'));
    restoreRewrite($paths->storage('packages/damaged.zip'), static fn(array $entries): array => ['content/assets.jsonl' => strtr($entries['content/assets.jsonl'], ['Cover' => 'Cuber'])] + $entries);

    $session = restoreSession(restoreInstall($paths, 'damaged.zip'));
    $damaged = restoreRun($paths, $session);
    $listed = restoreCall($paths, $session);
    $another = restoreCall($paths, $session, 'start', ['file' => 'revista.zip', 'password' => RESTORE_PASSWORD]);
    $busy = restoreCall($paths, $session, 'finish');
    restoreRun($paths, $session);
    restoreCall($paths, $session, 'confirm');
    $done = restoreRun($paths, $session);

    expect([json($damaged, 'job.state'), json($damaged, 'job.error')])->toBe(['failed', 'package_damaged'])
        ->and(json($damaged, 'job.report.problems'))->toBe([['path' => 'content/assets.jsonl', 'problem' => 'checksum']])
        ->and(array_column((array) json($listed, 'packages'), 'file'))->toContain('revista.zip')
        ->and(json($another, 'job.state'))->toBe('checking')
        ->and([$busy->getStatusCode(), json($busy, 'reason')])->toBe([409, 'restore_running'])
        ->and(json($done, 'installed'))->toBeTrue();

    $empty = restoreTarget($zip, 'damaged.zip');
    restoreRewrite($empty->storage('packages/damaged.zip'), static fn(array $entries): array => ['content/assets.jsonl' => strtr($entries['content/assets.jsonl'], ['Cover' => 'Cuber'])] + $entries);
    $session = restoreSession(restoreInstall($empty, 'damaged.zip'));
    restoreRun($empty, $session);
    $finished = restoreCall($empty, $session, 'finish');

    expect(json($finished, 'installed'))->toBeTrue()
        ->and(is_file($empty->config()))->toBeTrue()
        ->and(testContainer($empty)->liveSchema()->load()->models())->toBe([])
        ->and(testContainer($empty)->users()->findByCredentials('grace@example.com', TEST_PASSWORD))->not->toBeNull();
});

it('records the package\'s migrations and seeders as skipped: the content they would make comes with it', function (): void {
    $content = ContentFixture::create();
    $record = $content->record($content->categoryModel, ['name' => 'Travel']);
    $content->record($content->newsModel, ['title' => ['en' => 'Hello', 'ca' => 'Hola'], 'body' => 'Long text'], publish: false);
    operation($content->paths, $content->session, 'seeders.mark', ['recordId' => $record]);
    $started = operation($content->paths, $content->session, 'fields.convert', ['modelId' => $content->newsModel, 'id' => $content->fields['body'], 'type' => 'text']);
    $job = jsonText($started, 'job.id');

    foreach (['jobs.run', 'jobs.confirm', 'jobs.run', 'jobs.run'] as $step) {
        operation($content->paths, $content->session, $step, ['id' => $job]);
    }

    $paths = restoreTarget(restoreExport($content, ['type' => 'complete']));
    $session = restoreSession(restoreInstall($paths));
    restoreRun($paths, $session);
    restoreCall($paths, $session, 'confirm');
    $done = restoreRun($paths, $session);
    $connection = testContainer($paths)->connection();

    expect(json($done, 'job.report.result.project.schema'))->toBe(['models' => 3, 'migrations' => 1, 'seeders' => 1])
        ->and($connection->fetchAll('SELECT summary FROM ' . $connection->table('schema_migrations')))->toBe([['summary' => '{"origin":"skipped"}']])
        ->and($connection->fetchAll('SELECT outcome FROM ' . $connection->table('schema_seeders')))->toBe([['outcome' => 'skipped']])
        ->and(json(operation($paths, $session, 'schema.status'), 'seeders'))->toBe(0)
        ->and(json(operation($paths, $session, 'schema.history'), 'applications.0'))->toMatchArray(['backup' => null])
        ->and(json(operation($paths, $session, 'schema.history'), 'applications.0.summary.origin'))->toBe('package')
        ->and(testContainer($paths)->records()->countForModel($content->categoryModel))->toBe(1);
});

it('throttles wrong package passwords by address, and forgets them once installed without a package', function (): void {
    [, $zip] = restoreSource();
    $paths = restoreTarget($zip);

    for ($attempt = 0; $attempt < LoginThrottle::MAXIMUM_FAILURES; $attempt++) {
        restoreList($paths, 'not the password');
    }

    $throttled = restoreList($paths, RESTORE_PASSWORD);
    $installing = restoreInstall($paths);
    $elsewhere = request('POST', '/api/install/packages', $paths->root, server: ['REMOTE_ADDR' => '203.0.113.7'], json: json_encode(['password' => RESTORE_PASSWORD], JSON_THROW_ON_ERROR));

    expect($throttled->getStatusCode())->toBe(429)
        ->and(json($throttled, 'retryAfter'))->toBeGreaterThan(0)
        ->and($installing->getStatusCode())->toBe(429)
        ->and($elsewhere->getStatusCode())->toBe(200)
        ->and(is_file($paths->storage(InstallPasswordThrottle::FILE)))->toBeTrue();

    $empty = restoreInstall($paths, null);

    expect($empty->getStatusCode())->toBe(201)
        ->and(is_file($paths->config()))->toBeTrue()
        ->and(is_file($paths->storage(InstallPasswordThrottle::FILE)))->toBeFalse();
});

it('cancels a restore waiting for its password or stopped by an error, then installs from another package', function (): void {
    [$content, $zip] = restoreSource();
    $paths = restoreTarget($zip);
    $session = restoreSession(restoreInstall($paths));
    $running = restoreCall($paths, $session, 'cancel');
    restoreRun($paths, $session);

    $cancelled = restoreCall($paths, $session, 'cancel');

    expect([$running->getStatusCode(), json($running, 'reason')])->toBe([409, 'not_cancellable'])
        ->and(json($cancelled, 'job.state'))->toBe('cancelled')
        ->and(array_column((array) json($cancelled, 'packages'), 'file'))->not->toBe([]);

    copy($zip, $paths->storage('packages/old.zip'));
    restoreRewrite($paths->storage('packages/old.zip'), static function (array $entries): array {
        $manifest = (array) json_decode($entries[PackageManifest::FILE], true, 64, JSON_THROW_ON_ERROR);

        return [PackageManifest::FILE => (string) json_encode(['encryption' => null] + $manifest)] + $entries;
    });
    $listed = array_column((array) json(restoreCall($paths, $session), 'packages'), null, 'file');
    $wrongTries = [];

    for ($attempt = 0; $attempt <= LoginThrottle::MAXIMUM_FAILURES; $attempt++) {
        $wrongTries[] = restoreCall($paths, $session, 'start', ['file' => jsonText($cancelled, 'job.input.file'), 'password' => 'not the password']);
    }

    expect(packageOf($listed, 'old.zip', 'refusal.reason'))->toBe('package_unprotected')
        ->and([$wrongTries[0]->getStatusCode(), json($wrongTries[0], 'errors')])->toBe([422, ['packagePassword' => 'invalid']])
        ->and([end($wrongTries)->getStatusCode(), json(end($wrongTries), 'errors')])->toBe([429, ['packagePassword' => 'throttled']]);

    // Wrong passwords are forgotten for this test's next start, as after waiting.
    unlink($paths->storage(InstallPasswordThrottle::FILE));
    // The package now has a name of its own in the folder.
    $file = jsonText(restoreCall($paths, $session, 'start', ['file' => jsonText($cancelled, 'job.input.file'), 'password' => RESTORE_PASSWORD]), 'job.input.file');
    restoreRun($paths, $session);
    restoreCall($paths, $session, 'confirm');
    $conversion = restoreServices($paths)->jobs()->create(FieldConversionJob::KIND, $content->categoryModel, JobState::Converting, [], 0, 'admin') ?? throw new LogicException();
    $stopped = restoreRun($paths, $session);
    $cancelledAgain = restoreCall($paths, $session, 'cancel');
    restoreServices($paths)->jobs()->save($conversion->withState(JobState::Cancelled));
    $finished = restoreCall($paths, $session, 'finish');

    expect($file)->toBe(jsonText($cancelled, 'job.input.file'))
        ->and(json($stopped, 'job.error'))->toBe('converting')
        ->and(json($cancelledAgain, 'job.state'))->toBe('cancelled')
        ->and(json($finished, 'installed'))->toBeTrue();
});

it('throttles signing in to a restore, and refuses cross-site requests', function (): void {
    [, $zip] = restoreSource();
    $paths = restoreTarget($zip);
    $session = restoreSession(restoreInstall($paths));

    for ($attempt = 0; $attempt < LoginThrottle::MAXIMUM_FAILURES; $attempt++) {
        restoreCall($paths, null, 'sign-in', ['email' => 'grace@example.com', 'password' => 'not the password']);
    }

    $throttled = restoreCall($paths, null, 'sign-in', ['email' => 'grace@example.com', 'password' => TEST_PASSWORD]);
    $crossSite = request('POST', '/api/install/restore/run', $paths->root, server: ['HTTP_ORIGIN' => 'https://evil.example'], json: '{}', cookies: [Authenticator::SESSION_COOKIE => $session]);

    expect($throttled->getStatusCode())->toBe(429)
        ->and(json($throttled, 'retryAfter'))->toBeGreaterThan(0)
        ->and($crossSite->getStatusCode())->toBe(403)
        ->and(json(restoreCall($paths, $session), 'job.state'))->toBe('checking');
});
