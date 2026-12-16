<?php

declare(strict_types=1);

use Croon\Config\UpdateMode;
use Croon\Container;
use Croon\Database\Connection;
use Croon\Database\Migration;
use Croon\Database\Migrations\Migrations;
use Croon\Database\Migrator;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\Job;
use Croon\Jobs\JobState;
use Croon\License\License;
use Croon\License\LicenseFile;
use Croon\License\LicenseService;
use Croon\License\ProLicense;
use Croon\Operations\OperationConflict;
use Croon\Paths;
use Croon\Tests\Support\FakeHttp;
use Croon\Tests\Support\FakeProRelease;
use Croon\Tests\Support\FakeRelease;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Update\CodeSwap;
use Croon\Update\FeedRelease;
use Croon\Update\ProChecker;
use Croon\Update\ReleaseInstaller;
use Croon\Update\ReleaseSignature;
use Croon\Update\UpdateCheck;
use Croon\Update\UpdateRequirements;
use Psr\Log\NullLogger;

const RELEASE_FEED = 'https://updates.example.com/croon/stable.json';

/** The files of the installed version, 1.0.0. */
const INSTALLED_FILES = [
    '.htaccess' => "RewriteEngine On\n",
    'index.php' => "<?php // 1.0.0\n",
    'src/Application.php' => "<?php // Application 1.0.0\n",
    'src/Obsolete.php' => "<?php // only in 1.0.0\n",
    'vendor/autoload.php' => "<?php // autoload\n",
    'storage/.htaccess' => "Require all denied\n",
    'media/.htaccess' => "# the site's own media rules\n",
    'schema/models/post.json' => "{\"id\": \"post\"}\n",
    'pro/manifest.json' => "{\"format\": 1}\n",
    'extensions/acme/extension.json' => "{\"name\": \"acme\"}\n",
];

/** The files of the release, 1.1.0. */
const RELEASE_FILES = [
    '.htaccess' => "RewriteEngine On\n",
    'index.php' => "<?php // 1.1.0\n",
    'src/Application.php' => "<?php // Application 1.1.0\n",
    'src/Update/New.php' => "<?php // new in 1.1.0\n",
    'vendor/autoload.php' => "<?php // autoload\n",
    'assets/panel/index.html' => "<!doctype html><title>1.1.0</title>\n",
    'storage/.htaccess' => "# from the release\n",
    'media/.htaccess' => "# from the release\n",
    'schema/models/post.json' => "{\"id\": \"replaced\"}\n",
    'pro/manifest.json' => "# from the release\n",
    'extensions/acme/extension.json' => "# from the release\n",
    'config.php' => "<?php return [];\n",
];

/**
 * A migration the release brings, to see that it runs after the swap.
 */
final readonly class ReleaseMigration implements Migration
{
    public function id(): string
    {
        return '2099_01_01_000001_release_test';
    }

    public function up(Connection $connection): void
    {
        $connection->execute('CREATE TABLE IF NOT EXISTS ' . $connection->table('release_test') . ' (id INTEGER)');
    }
}

/**
 * An installed 1.0.0 with its code files, and a signed 1.1.0 release
 * served by a fake feed.
 *
 * @return array{Paths, Container, FakeRelease, FakeHttp}
 */
function updatableInstallation(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    $container = new Container($paths);
    $container->connection();

    foreach (INSTALLED_FILES as $path => $contents) {
        $folder = dirname($paths->root . '/' . $path);

        if (! is_dir($folder)) {
            mkdir($folder, 0777, true);
        }

        file_put_contents($paths->root . '/' . $path, $contents);
    }

    $release = FakeRelease::build($paths->storage('release-files'), '1.1.0', RELEASE_FILES);
    $http = new FakeHttp([
        RELEASE_FEED => $release->feed(),
        'https://updates.example.com/croon/croon-1.1.0.json' => $release->envelope,
        'https://updates.example.com/croon/croon-1.1.0.zip' => (string) file_get_contents($release->archive),
    ]);

    return [$paths, $container, $release, $http];
}

/**
 * The installer as version `$version` of the code would run it.
 */
function releaseInstaller(Container $container, FakeHttp $http, FakeRelease $release, string $version = '1.0.0', int $chunkBytes = ReleaseInstaller::CHUNK_BYTES, ?int $proContract = null, ?ProChecker $pro = null, UpdateMode $mode = UpdateMode::Builtin): ReleaseInstaller
{
    $store = $container->updateStore();
    $root = $container->paths->root;

    return new ReleaseInstaller(
        $version,
        $http,
        new ReleaseSignature([$release->publicKey]),
        $store,
        new CodeSwap($root, $store, $container->maintenance()),
        $container->maintenance(),
        new UpdateRequirements($root, $store, PHP_VERSION, ['dom', 'sodium', 'zip']),
        $container->jobs(),
        new Migrator($container->connection(), [...Migrations::all(), new ReleaseMigration()]),
        $container->paths->storage('migrate.lock'),
        $container->clock,
        new NullLogger(),
        $pro ?? (new Container($container->paths, http: $http))->proChecker(),
        $chunkBytes,
        $proContract,
        $mode,
    );
}

function releaseCheck(FakeRelease $release): UpdateCheck
{
    return new UpdateCheck(
        new DateTimeImmutable(),
        new FeedRelease('1.1.0', 'https://updates.example.com/croon/croon-1.1.0.json', 'https://updates.example.com/croon/croon-1.1.0.zip'),
        $release->envelope,
        $release->manifest,
    );
}

/**
 * Runs batches while the job runs without an error; returns the job and
 * how many batches it took.
 *
 * @return array{Job, int}
 */
function runRelease(Container $container, ReleaseInstaller $installer, Job $job, int $records = BatchLimits::RECORDS): array
{
    $batches = 0;

    while ($job->state->runs() && $job->error === null && $batches < 200) {
        $job = $container->jobs()->save($installer->run($job, new BatchLimits(records: $records)));
        $batches++;
    }

    return [$job, $batches];
}

/**
 * Contents of the installation's files, by path.
 *
 * @param  list<string>  $paths
 * @return array<string, string|null>
 */
function installedFiles(Paths $installation, array $paths): array
{
    $files = [];

    foreach ($paths as $path) {
        $file = $installation->root . '/' . $path;
        $files[$path] = is_file($file) ? (string) file_get_contents($file) : null;
    }

    return $files;
}

/**
 * The rule file at `$path` as this version of Croon ships it.
 */
function shippedRules(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
}

function conflictReason(Closure $action): string
{
    try {
        $action();
    } catch (OperationConflict $exception) {
        return $exception->reason;
    }

    return 'none';
}

it('downloads in ranges, verifies, and stages a release, then waits for confirmation', function (): void {
    [, $container, $release, $http] = updatableInstallation();
    $installer = releaseInstaller($container, $http, $release, chunkBytes: 200);

    [$job, $batches] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'), records: 2);

    expect($job->state)->toBe(JobState::Checked)
        ->and($job->error)->toBeNull()
        ->and($job->report['stage'])->toBe('ready')
        ->and($job->report['changes'])->toBe(['changed' => 3, 'added' => 1, 'removed' => 2, 'kept' => ['storage/.htaccess', 'media/.htaccess']])
        ->and($batches)->toBeGreaterThan(3)
        ->and($http->requests[1][1])->toBe(200)
        ->and(file_get_contents($container->updateStore()->path('staging/src/Update/New.php')))->toBe(RELEASE_FILES['src/Update/New.php']);
});

it('replaces the code, runs migrations in the new version, and leaves maintenance mode', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));

    [$swapped] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));

    expect($swapped->error)->toBe('old_code_running')
        ->and($swapped->report['stage'])->toBe('migrate')
        ->and($container->maintenance()->isOn(new DateTimeImmutable()))->toBeTrue()
        ->and(installedFiles($paths, ['index.php', 'src/Update/New.php', 'src/Obsolete.php', 'assets/panel/index.html']))->toBe([
            'index.php' => RELEASE_FILES['index.php'],
            'src/Update/New.php' => RELEASE_FILES['src/Update/New.php'],
            'src/Obsolete.php' => null,
            'assets/panel/index.html' => RELEASE_FILES['assets/panel/index.html'],
        ]);

    // The next request runs the new code.
    $newCode = releaseInstaller($container, $http, $release, version: '1.1.0');
    [$done] = runRelease($container, $newCode, $swapped->withError('retry')->advanced($swapped->checkpoint, 1, 1, $swapped->report, $swapped->data));

    expect($done->state)->toBe(JobState::Done)
        ->and($done->report['stage'])->toBe('done')
        ->and($container->maintenance()->isOn(new DateTimeImmutable()))->toBeFalse()
        ->and($container->connection()->fetchValue('SELECT COUNT(*) FROM ' . $container->connection()->table('migrations') . " WHERE id = '2099_01_01_000001_release_test'"))->toBe(1)
        ->and(is_dir($container->updateStore()->path('staging')))->toBeFalse()
        ->and(file_get_contents($container->updateStore()->path('rollback/files/index.php')))->toBe(INSTALLED_FILES['index.php'])
        ->and(file_get_contents($container->updateStore()->path('rollback/files/src/Obsolete.php')))->toBe(INSTALLED_FILES['src/Obsolete.php']);
});

it('never touches config.php, storage, media, schema, Pro, or extensions', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $config = (string) file_get_contents($paths->config());
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
    runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));

    expect(file_get_contents($paths->config()))->toBe($config)
        ->and(installedFiles($paths, ['storage/.htaccess', 'media/.htaccess', 'schema/models/post.json', 'pro/manifest.json', 'extensions/acme/extension.json']))->toBe([
            'storage/.htaccess' => INSTALLED_FILES['storage/.htaccess'],
            'media/.htaccess' => INSTALLED_FILES['media/.htaccess'],
            'schema/models/post.json' => INSTALLED_FILES['schema/models/post.json'],
            'pro/manifest.json' => INSTALLED_FILES['pro/manifest.json'],
            'extensions/acme/extension.json' => INSTALLED_FILES['extensions/acme/extension.json'],
        ]);
});

it('replaces a rule file Croon shipped and adds a missing one', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    // The media rules as a release shipped them, uploaded by an FTP client that converted the line endings.
    file_put_contents($paths->root . '/media/.htaccess', str_replace("\n", "\r\n", shippedRules('media/.htaccess')));
    unlink($paths->root . '/storage/.htaccess');
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));

    [$swapped] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));

    expect($ready->report['changes'])->toBe(['changed' => 4, 'added' => 2, 'removed' => 2, 'kept' => []])
        ->and($swapped->error)->toBe('old_code_running')
        ->and(installedFiles($paths, ['media/.htaccess', 'storage/.htaccess']))->toBe([
            'media/.htaccess' => RELEASE_FILES['media/.htaccess'],
            'storage/.htaccess' => RELEASE_FILES['storage/.htaccess'],
        ]);
});

it('keeps a rule file the site\'s owner edited and reports it', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    file_put_contents($paths->root . '/media/.htaccess', shippedRules('media/.htaccess') . "# the site's own rule\n");
    file_put_contents($paths->root . '/storage/.htaccess', shippedRules('storage/.htaccess'));
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));

    [$swapped] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));

    expect($ready->report['changes'])->toBe(['changed' => 4, 'added' => 1, 'removed' => 2, 'kept' => ['media/.htaccess']])
        ->and($swapped->report['changes'])->toBe($ready->report['changes'])
        ->and(installedFiles($paths, ['media/.htaccess', 'storage/.htaccess']))->toBe([
            'media/.htaccess' => shippedRules('media/.htaccess') . "# the site's own rule\n",
            'storage/.htaccess' => RELEASE_FILES['storage/.htaccess'],
        ]);
});

it('keeps a rule file the web server cannot write, and reports it, instead of stopping the update', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    file_put_contents($paths->root . '/media/.htaccess', shippedRules('media/.htaccess'));
    file_put_contents($paths->root . '/storage/.htaccess', shippedRules('storage/.htaccess'));
    chmod($paths->root . '/media/.htaccess', 0444);
    $installer = releaseInstaller($container, $http, $release);

    try {
        [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
        [$swapped] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));
    } finally {
        chmod($paths->root . '/media/.htaccess', 0644);
    }

    expect($ready->report['changes'] ?? null)->toMatchArray(['kept' => ['media/.htaccess']])
        ->and($swapped->state)->not->toBe($ready->state)
        ->and(file_get_contents($paths->root . '/media/.htaccess'))->toBe(shippedRules('media/.htaccess'));
});

it('keeps a rule file in a folder the web server cannot write, and reports it, instead of stopping the update', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    file_put_contents($paths->root . '/media/.htaccess', shippedRules('media/.htaccess'));
    file_put_contents($paths->root . '/storage/.htaccess', shippedRules('storage/.htaccess'));
    chmod($paths->root . '/media', 0555);
    $installer = releaseInstaller($container, $http, $release);

    try {
        [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
        [$swapped] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));
    } finally {
        chmod($paths->root . '/media', 0755);
    }

    expect($ready->report['changes'] ?? null)->toMatchArray(['kept' => ['media/.htaccess']])
        ->and($swapped->state)->not->toBe($ready->state)
        ->and(file_get_contents($paths->root . '/media/.htaccess'))->toBe(shippedRules('media/.htaccess'));
})->skip(fn(): bool => function_exists('posix_getuid') && posix_getuid() === 0, 'root writes anywhere');

it('keeps a copy of the rule files it replaces, and puts them back on a rollback', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    file_put_contents($paths->root . '/media/.htaccess', shippedRules('media/.htaccess'));
    unlink($paths->root . '/storage/.htaccess');
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
    runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));
    $store = $container->updateStore();

    expect(file_get_contents($store->path('rollback/files/media/.htaccess')))->toBe(shippedRules('media/.htaccess'))
        ->and($store->readJson('rollback/rollback.json')['added'] ?? [])->toContain('storage/.htaccess');

    $restored = (new CodeSwap($paths->root, $store, $container->maintenance()))->restore();

    expect($restored)->toBeTrue()
        ->and(installedFiles($paths, ['media/.htaccess', 'storage/.htaccess']))->toBe([
            'media/.htaccess' => shippedRules('media/.htaccess'),
            'storage/.htaccess' => null,
        ]);
});

it('undoes a swap that fails halfway and lets it be tried again', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
    // A file where the release needs a folder makes writing the new code fail after it started.
    file_put_contents($paths->root . '/src/Update', 'in the way');

    [$failed] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));

    expect($failed->state)->toBe(JobState::Checked)
        ->and($failed->error)->toBe('swap_failed')
        ->and($container->maintenance()->isOn(new DateTimeImmutable()))->toBeFalse()
        ->and(installedFiles($paths, array_keys(INSTALLED_FILES)))->toBe(INSTALLED_FILES)
        ->and(file_get_contents($paths->root . '/src/Update'))->toBe('in the way')
        ->and(file_get_contents($paths->root . '/assets/panel/index.html'))->toBe(TemporaryInstallation::SHELL);
});

it('undoes a swap a timeout stopped before comparing versions, and keeps the release staged', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
    $confirmed = $container->jobs()->save($installer->confirm($ready));
    $store = $container->updateStore();
    // The swap had kept its copies and written the release's Application.php when the timeout stopped it.
    $store->writeJson('rollback/rollback.json', ['job' => $confirmed->id, 'state' => 'swapping', 'from' => '1.0.0', 'to' => '1.1.0', 'added' => [], 'replaced' => ['index.php', 'src/Application.php']]);
    $store->write('rollback/files/index.php', INSTALLED_FILES['index.php']);
    $store->write('rollback/files/src/Application.php', INSTALLED_FILES['src/Application.php']);
    file_put_contents($paths->root . '/src/Application.php', RELEASE_FILES['src/Application.php']);
    $container->maintenance()->enter(new DateTimeImmutable(), 'update');

    // The next request loads the release's Application.php, so it reports the target version.
    [$recovered] = runRelease($container, releaseInstaller($container, $http, $release, version: '1.1.0'), $confirmed);

    expect($recovered->state)->toBe(JobState::Checked)
        ->and($recovered->error)->toBe('swap_failed')
        ->and($recovered->report['stage'])->toBe('ready')
        ->and($container->maintenance()->isOn(new DateTimeImmutable()))->toBeFalse()
        ->and(installedFiles($paths, array_keys(INSTALLED_FILES)))->toBe(INSTALLED_FILES)
        ->and(is_dir($store->path('staging')))->toBeTrue();

    // Tried again from the restored code, the update goes through.
    [$swapped] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($recovered)));

    expect($swapped->error)->toBe('old_code_running')
        ->and(installedFiles($paths, ['index.php', 'src/Application.php']))->toBe([
            'index.php' => RELEASE_FILES['index.php'],
            'src/Application.php' => RELEASE_FILES['src/Application.php'],
        ]);
});

it('refuses a staged file changed after it was checked, even at the same size', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
    $staged = $container->updateStore()->path('staging/index.php');
    file_put_contents($staged, str_replace('1.1.0', 'X.X.X', (string) file_get_contents($staged)));

    [$failed] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));

    expect($failed->state)->toBe(JobState::Failed)
        ->and($failed->error)->toBe('archive_mismatch')
        ->and($container->maintenance()->isOn(new DateTimeImmutable()))->toBeFalse()
        ->and(installedFiles($paths, array_keys(INSTALLED_FILES)))->toBe(INSTALLED_FILES);
});

it('refuses another signed manifest put in place of the one being installed', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
    $older = FakeRelease::build($paths->storage('older'), '1.0.1', RELEASE_FILES, $release->secretKey);
    $container->updateStore()->write('work/manifest.json', $older->envelope);

    [$failed] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));

    expect($failed->state)->toBe(JobState::Failed)
        ->and($failed->error)->toBe('version_mismatch')
        ->and(installedFiles($paths, array_keys(INSTALLED_FILES)))->toBe(INSTALLED_FILES);
});

it('refuses to swap in a release that is not newer than the running code', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
    $confirmed = $container->jobs()->save($installer->confirm($ready));

    [$failed] = runRelease($container, releaseInstaller($container, $http, $release, version: '1.2.0'), $confirmed);

    expect($failed->error)->toBe('not_newer')
        ->and(installedFiles($paths, array_keys(INSTALLED_FILES)))->toBe(INSTALLED_FILES);
});

it('keeps the copies and maintenance mode when an interrupted swap cannot be undone', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $store = $container->updateStore();
    $store->writeJson('rollback/rollback.json', ['job' => 'stopped', 'state' => 'swapping', 'from' => '1.0.0', 'to' => '1.1.0', 'added' => [], 'replaced' => ['index.php']]);
    $store->write('rollback/files/index.php', INSTALLED_FILES['index.php']);
    file_put_contents($paths->root . '/index.php', RELEASE_FILES['index.php']);
    $swap = new CodeSwap($paths->root, $store, $container->maintenance());
    chmod($paths->root, 0o555);

    try {
        $reason = 'none';
        $swap->swap('next', $release->manifest, $store->path('staging'), '1.0.0', new DateTimeImmutable());
    } catch (Croon\Update\UpdateFailed $exception) {
        $reason = $exception->reason;
    } finally {
        chmod($paths->root, 0o755);
    }

    expect($reason)->toBe('rollback_failed')
        ->and(file_get_contents($store->path('rollback/files/index.php')))->toBe(INSTALLED_FILES['index.php'])
        ->and($container->maintenance()->reason(new DateTimeImmutable('+1 day')))->toBe('rollback_failed');
})->skip(fn(): bool => function_exists('posix_getuid') && posix_getuid() === 0, 'root writes anywhere');

it('stays in maintenance past its lapse while a swap journal says swapping', function (): void {
    [, $container] = updatableInstallation();
    $container->maintenance()->enter(new DateTimeImmutable('-1 hour'), 'update');

    expect($container->maintenance()->isOn(new DateTimeImmutable()))->toBeFalse();

    $container->updateStore()->writeJson('rollback/rollback.json', ['job' => 'x', 'state' => 'swapping', 'added' => [], 'replaced' => []]);

    expect($container->maintenance()->isOn(new DateTimeImmutable()))->toBeTrue();
});

it('restores the installation from the journal of a swap a timeout stopped', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $store = $container->updateStore();
    $store->writeJson('rollback/rollback.json', ['job' => 'stopped', 'state' => 'swapping', 'from' => '1.0.0', 'to' => '1.1.0', 'added' => ['src/Update/New.php'], 'replaced' => ['index.php', 'src/Application.php']]);
    $store->write('rollback/files/index.php', INSTALLED_FILES['index.php']);
    file_put_contents($paths->root . '/index.php', RELEASE_FILES['index.php']);
    mkdir($paths->root . '/src/Update');
    file_put_contents($paths->root . '/src/Update/New.php', RELEASE_FILES['src/Update/New.php']);

    $restored = (new CodeSwap($paths->root, $store, $container->maintenance()))->restore();

    expect($restored)->toBeTrue()
        ->and(installedFiles($paths, ['index.php', 'src/Application.php', 'src/Update/New.php']))->toBe([
            'index.php' => INSTALLED_FILES['index.php'],
            'src/Application.php' => INSTALLED_FILES['src/Application.php'],
            'src/Update/New.php' => null,
        ]);
});

it('checks write access before it changes anything', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
    chmod($paths->root . '/src', 0o555);

    try {
        [$blocked] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));
    } finally {
        chmod($paths->root . '/src', 0o755);
    }

    expect($blocked->state)->toBe(JobState::Checked)
        ->and($blocked->error)->toBe('not_writable')
        ->and(installedFiles($paths, array_keys(INSTALLED_FILES)))->toBe(INSTALLED_FILES)
        ->and(is_dir($container->updateStore()->path('rollback')))->toBeFalse();
})->skip(fn(): bool => function_exists('posix_getuid') && posix_getuid() === 0, 'root writes anywhere');

it('never overwrites a development copy of Croon', function (string $copy): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));
    if ($copy === 'source') {
        mkdir($paths->root . '/panel/src', 0o777, true);
        file_put_contents($paths->root . '/panel/install.html', '<!doctype html>');
    } else {
        // The code comes from another folder, as in Croon's own tests.
        rename($paths->root . '/vendor', $paths->root . '/vendor-source');
        symlink($paths->root . '/vendor-source', $paths->root . '/vendor');
    }

    [$refused] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));

    expect($refused->error)->toBe('development_checkout')
        ->and(installedFiles($paths, array_keys(INSTALLED_FILES)))->toBe(INSTALLED_FILES);
})->with(['Croon\'s source' => 'source', 'linked code folders' => 'linked']);

it('updates a project\'s Git repository, leaving the repository itself alone', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    mkdir($paths->root . '/.git');
    file_put_contents($paths->root . '/.git/HEAD', "ref: refs/heads/main\n");
    $installer = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));

    [$swapped] = runRelease($container, $installer, $container->jobs()->save($installer->confirm($ready)));

    expect($swapped->error)->toBe('old_code_running')
        ->and(installedFiles($paths, ['index.php', 'src/Update/New.php']))->toBe([
            'index.php' => RELEASE_FILES['index.php'],
            'src/Update/New.php' => RELEASE_FILES['src/Update/New.php'],
        ])
        ->and(file_get_contents($paths->root . '/.git/HEAD'))->toBe("ref: refs/heads/main\n");
});

it('does not start an update, from the feed or an upload, where the deployment updates the code', function (): void {
    [, $container, $release, $http] = updatableInstallation();
    $installer = releaseInstaller($container, $http, $release, mode: UpdateMode::Deployment);

    expect(fn() => $installer->startFromCheck(releaseCheck($release), 'actor'))
        ->toThrow(OperationConflict::class, 'updates_by_deployment')
        ->and(fn() => $installer->startFromUpload('/nowhere.zip', $release->envelope, 'actor'))
        ->toThrow(OperationConflict::class, 'updates_by_deployment');
});

it('does not replace the code of a job confirmed after the installation moved to deployment updates', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $builtin = releaseInstaller($container, $http, $release);
    [$ready] = runRelease($container, $builtin, $builtin->startFromCheck(releaseCheck($release), 'actor'));
    $deployment = releaseInstaller($container, $http, $release, mode: UpdateMode::Deployment);

    [$refused] = runRelease($container, $deployment, $container->jobs()->save($deployment->confirm($ready)));

    expect($refused->error)->toBe('updates_by_deployment')
        ->and(installedFiles($paths, array_keys(INSTALLED_FILES)))->toBe(INSTALLED_FILES);
});

it('ends the job when the archive does not match its signed manifest', function (): void {
    [, $container, $release, $http] = updatableInstallation();
    $url = 'https://updates.example.com/croon/croon-1.1.0.zip';
    $archive = $http->answers[$url];
    assert(is_string($archive));
    $http->answers[$url] = substr_replace($archive, 'X', 100, 1);
    $installer = releaseInstaller($container, $http, $release);

    [$job] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));

    expect($job->state)->toBe(JobState::Failed)
        ->and($job->error)->toBe('archive_mismatch')
        ->and(is_dir($container->updateStore()->path('work')))->toBeFalse();
});

it('takes the whole archive from servers that ignore ranges', function (): void {
    [, $container, $release, $http] = updatableInstallation();
    $http->ignoreRanges = true;
    $installer = releaseInstaller($container, $http, $release, chunkBytes: 200);

    [$job] = runRelease($container, $installer, $installer->startFromCheck(releaseCheck($release), 'actor'));

    expect($job->state)->toBe(JobState::Checked)->and($job->error)->toBeNull();
});

it('continues an interrupted download where it stopped', function (): void {
    [, $container, $release, $http] = updatableInstallation();
    $url = 'https://updates.example.com/croon/croon-1.1.0.zip';
    $installer = releaseInstaller($container, $http, $release, chunkBytes: 300);
    $job = $container->jobs()->save($installer->run($installer->startFromCheck(releaseCheck($release), 'actor'), new BatchLimits(records: 1)));
    $http->unreachable = [$url];

    $stopped = $container->jobs()->save($installer->run($job, new BatchLimits(records: 1)));
    $http->unreachable = [];
    [$ready] = runRelease($container, $installer, $stopped->withError('retry')->advanced($stopped->checkpoint, $stopped->processed, $stopped->total, $stopped->report, $stopped->data));

    expect($stopped->error)->toBe('unreachable')
        ->and($stopped->processed)->toBe(300)
        ->and($ready->state)->toBe(JobState::Checked)
        ->and(array_slice(array_column($http->requests, 1), 0, 4))->toBe([0, 300, 300, 600]);
});

it('refuses releases that are not newer, not trusted, or not runnable here', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $other = FakeRelease::build($paths->storage('other'), '1.1.0', RELEASE_FILES);
    $tooNew = FakeRelease::build($paths->storage('too-new'), '1.2.0', RELEASE_FILES, $release->secretKey, php: '99.0.0');

    expect(conflictReason(fn() => releaseInstaller($container, $http, $release, version: '1.1.0')->startFromCheck(releaseCheck($release), 'actor')))->toBe('not_newer')
        ->and(conflictReason(fn() => releaseInstaller($container, $http, $release)->startFromUpload($other->archive, $other->envelope, 'actor')))->toBe('signature_invalid')
        ->and(conflictReason(fn() => releaseInstaller($container, $http, $release)->startFromUpload($tooNew->archive, $tooNew->envelope, 'actor')))->toBe('requirements')
        ->and(conflictReason(fn() => releaseInstaller($container, $http, $release)->startFromCheck(null, 'actor')))->toBe('no_update');
});

it('refuses a release of another major version while Pro made for this one is loaded', function (): void {
    [, $container, $release, $http] = updatableInstallation();

    expect(conflictReason(fn() => releaseInstaller($container, $http, $release, proContract: 0)->startFromCheck(releaseCheck($release), 'actor')))->toBe('pro_unsupported')
        ->and(conflictReason(fn() => releaseInstaller($container, $http, $release, proContract: 0)->startFromUpload($release->archive, $release->envelope, 'actor')))->toBe('pro_unsupported')
        ->and(releaseInstaller($container, $http, $release, proContract: 1)->startFromCheck(releaseCheck($release), 'actor')->state->value)->toBe('checking');
});

it('installs a release of another major version once the Pro offered for it is accepted', function (): void {
    [$paths, $container, $release, $http] = updatableInstallation();
    $pro = FakeProRelease::build($paths->storage('pro-release'), '2.0.0', $release->secretKey, contract: 1);
    $http->posts['https://licenses.example.com/v1/pro'] = [200, $pro->offer()];
    $http->answers['https://licenses.example.com/files/croon-pro-2.0.0.json'] = $pro->envelope;
    $service = new LicenseService($http, 'https://licenses.example.com');
    $license = new LicenseFile($paths->storage('license.json'));
    $checker = new ProChecker($http, new ReleaseSignature([$release->publicKey]), $container->proUpdateStore(), $service, new ProLicense($service, $license), '0.5.0');
    $installer = releaseInstaller($container, $http, $release, proContract: 0, pro: $checker);
    $conflict = static function (callable $start): array {
        try {
            $start();
        } catch (OperationConflict $exception) {
            return [$exception->reason, $exception->details['why'] ?? $exception->details['pro'] ?? null];
        }

        return [];
    };
    $fromCheck = static fn(bool $accept): Closure => static fn(): Job => $installer->startFromCheck(releaseCheck($release), 'actor', $accept);
    $fromUpload = static fn(bool $accept): Closure => static fn(): Job => $installer->startFromUpload($release->archive, $release->envelope, 'actor', $accept);

    // No key, a key whose license covers none, one refused, and no answer: refused, accepted or not.
    expect($conflict($fromCheck(true)))->toBe(['pro_unsupported', 'no_license']);
    $license->write(new License('CROON-AAAA-BBBB-1234', null, [], new DateTimeImmutable()));
    $offer = $http->posts['https://licenses.example.com/v1/pro'];
    $http->posts['https://licenses.example.com/v1/pro'] = [200, '{"release": null}'];
    expect($conflict($fromCheck(true)))->toBe(['pro_unsupported', 'no_release']);
    $http->posts['https://licenses.example.com/v1/pro'] = [403, '{"error": "license_ended"}'];
    expect($conflict($fromUpload(true)))->toBe(['pro_unsupported', 'license_ended']);
    $http->unreachable = ['https://licenses.example.com/v1/pro'];
    expect($conflict($fromCheck(true)))->toBe(['pro_unsupported', 'unreachable']);
    $http->unreachable = [];
    $http->posts['https://licenses.example.com/v1/pro'] = $offer;

    expect($conflict($fromCheck(false)))->toBe(['pro_needs_update', '2.0.0'])
        ->and($conflict($fromUpload(false)))->toBe(['pro_needs_update', '2.0.0'])
        ->and(is_file($release->archive))->toBeTrue()
        ->and(end($http->posted))->toBe(['https://licenses.example.com/v1/pro', ['key' => 'CROON-AAAA-BBBB-1234', 'contract' => 1]])
        ->and($fromCheck(true)()->state)->toBe(JobState::Checking);
});

it('installs an uploaded archive without contacting the feed', function (): void {
    [$paths, $container, $release] = updatableInstallation();
    $http = new FakeHttp();
    $upload = $paths->storage('uploaded.zip');
    copy($release->archive, $upload);
    $installer = releaseInstaller($container, $http, $release);

    [$job] = runRelease($container, $installer, $installer->startFromUpload($upload, $release->envelope, 'actor'));

    expect($job->state)->toBe(JobState::Checked)
        ->and($job->input['source'])->toBe('upload')
        ->and($http->requests)->toBe([])
        ->and(is_file($upload))->toBeFalse();
});
