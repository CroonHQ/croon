<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Auth\Authenticator;
use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\UpdateConfig;
use Croon\Config\UpdateMode;
use Croon\Container;
use Croon\Paths;
use Croon\Tests\Support\FakeHttp;
use Croon\Tests\Support\FakePro;
use Croon\Tests\Support\FakeProRelease;
use Croon\Tests\Support\FakeRelease;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Update\ReleaseManifest;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const UPDATE_FEED = 'https://updates.example.com/croon/stable.json';

/**
 * An installation that trusts a test release key and reads a fake feed
 * announcing 9.0.0, with an admin signed in.
 *
 * @return array{Paths, FakeHttp, FakeRelease, array{admin: string}}
 */
function updateFixture(UpdateMode $mode = UpdateMode::Builtin): array
{
    $paths = TemporaryInstallation::create(installed: true);
    $release = FakeRelease::build($paths->storage('release-files'), '9.0.0', [
        'index.php' => "<?php // 9.0.0\n",
        'src/Application.php' => "<?php // 9.0.0\n",
    ]);
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, new UpdateConfig(UPDATE_FEED, [base64_encode($release->publicKey)], mode: $mode)));
    $http = new FakeHttp([
        UPDATE_FEED => $release->feed(),
        'https://updates.example.com/croon/croon-9.0.0.json' => $release->envelope,
        'https://updates.example.com/croon/croon-9.0.0.zip' => (string) file_get_contents($release->archive),
    ]);

    createUser($paths, Role::Admin, 'admin@example.com');

    return [$paths, $http, $release, ['admin' => signIn($paths, 'admin@example.com')]];
}

/**
 * Sends a request to the installation with `$http` as its outbound client.
 *
 * @param  array<string, mixed>|null  $input
 */
function updateRequest(Paths $paths, FakeHttp $http, string $method, string $uri, ?string $session = null, ?array $input = null): Response
{
    $request = Request::create($uri, $method, cookies: $session === null ? [] : [Authenticator::SESSION_COOKIE => $session], content: $input === null ? null : json_encode((object) $input, JSON_THROW_ON_ERROR));
    $request->headers->set('Content-Type', 'application/json');

    return (new Application(new Container($paths, http: $http, packages: testContainerPackages())))->handle($request);
}

/**
 * Runs `updates.run` while the job runs without an error.
 *
 * @param  array<mixed>  $job
 * @return array<mixed>
 */
function runUpdate(Paths $paths, FakeHttp $http, string $session, array $job): array
{
    for ($batch = 0; ($job['state'] ?? null) === 'checking' || ($job['state'] ?? null) === 'converting'; $batch++) {
        if (($job['error'] ?? null) !== null || $batch > 50) {
            break;
        }

        $answer = json(updateRequest($paths, $http, 'POST', '/api/admin/updates.run', $session, ['id' => $job['id'] ?? '']), 'job');
        $job = is_array($answer) ? $answer : [];
    }

    return $job;
}

it('lets only admins check for and install updates', function (Role $role): void {
    [$paths, $http] = updateFixture();
    createUser($paths, $role, 'someone@example.com');
    $session = signIn($paths, 'someone@example.com');

    foreach (['updates.status', 'updates.check', 'updates.start', 'updates.upload', 'updates.run', 'updates.confirm', 'updates.cancel'] as $operation) {
        expect(updateRequest($paths, $http, 'POST', '/api/admin/' . $operation, $session, ['version' => '9.0.0'])->getStatusCode())->toBe(403);
    }

    expect($http->requests)->toBe([]);
})->with([Role::Developer, Role::Editor]);

it('shows the installed version and checks the feed only when asked', function (): void {
    [$paths, $http, , $sessions] = updateFixture();

    $status = updateRequest($paths, $http, 'POST', '/api/admin/updates.status', $sessions['admin']);

    expect($status->getStatusCode())->toBe(200)
        ->and(json($status, 'version'))->toBe(Application::VERSION)
        ->and(json($status, 'trusted'))->toBeTrue()
        ->and(json($status, 'repository'))->toBeFalse()
        ->and(json($status, 'check'))->toBeNull()
        ->and($http->requests)->toBe([]);

    $check = updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']);

    expect(json($check, 'check.latest'))->toBe('9.0.0')
        ->and(json($check, 'check.available.version'))->toBe('9.0.0')
        ->and(json($check, 'check.available.notes'))->toBe('https://example.com/notes/9.0.0')
        ->and(array_column((array) json($check, 'check.available.requirements'), 'id'))->toBe(['php', 'extensions', 'sodium', 'zip', 'writable', 'disk_space'])
        ->and(count($http->requests))->toBe(2);

    // Shown again for a day without asking the feed.
    expect(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.status', $sessions['admin']), 'check.available.version'))->toBe('9.0.0')
        ->and(count($http->requests))->toBe(2);
});

it('says when the installation folder is a Git repository', function (): void {
    [$paths, $http, , $sessions] = updateFixture();
    mkdir($paths->root . '/.git');

    expect(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.status', $sessions['admin']), 'repository'))->toBeTrue();
});

it('announces newer releases but installs none where the deployment updates the code', function (): void {
    [$paths, $http, , $sessions] = updateFixture(UpdateMode::Deployment);

    $check = updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']);
    $status = updateRequest($paths, $http, 'POST', '/api/admin/updates.status', $sessions['admin']);
    $start = updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '9.0.0']);
    $upload = updateRequest($paths, $http, 'POST', '/api/admin/updates.upload', $sessions['admin'], ['upload' => str_repeat('a', 32), 'manifest' => 'x']);

    expect(json($check, 'check.available.version'))->toBe('9.0.0')
        ->and(json($status, 'mode'))->toBe('deployment')
        ->and($start->getStatusCode())->toBe(409)
        ->and(json($start, 'reason'))->toBe('updates_by_deployment')
        ->and(json($upload, 'reason'))->toBe('updates_by_deployment');
});

it('reports a feed that cannot be reached or a release that does not verify', function (): void {
    [$paths, $http, , $sessions] = updateFixture();
    $http->unreachable = [UPDATE_FEED];

    expect(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']), 'check.error'))->toBe('unreachable');

    $http->unreachable = [];
    $http->answers['https://updates.example.com/croon/croon-9.0.0.json'] = FakeRelease::build($paths->storage('other'), '9.0.0', ['index.php' => 'x'])->envelope;

    expect(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']), 'check.error'))->toBe('signature_invalid');
});

it('keeps an installation whose Pro is made for its major on that major, naming the newer one', function (): void {
    [$paths, $http, , $sessions] = updateFixture();
    FakePro::install($paths);

    $check = updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']);

    expect(json($check, 'check.error'))->toBeNull()
        ->and(json($check, 'check.latest'))->toBeNull()
        ->and(json($check, 'check.available'))->toBeNull()
        ->and(json($check, 'check.heldBack'))->toBe('9.0.0')
        ->and(json($check, 'check.next.version'))->toBe('9.0.0')
        ->and(json($check, 'check.next.pro'))->toBe(['version' => null, 'error' => 'no_license']);

    $refused = updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '9.0.0', 'acceptPro' => true]);

    expect([json($refused, 'reason'), json($refused, 'why')])->toBe(['pro_unsupported', 'no_license'])
        ->and(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '8.0.0']), 'reason'))->toBe('version_changed')
        ->and(updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '9.0.0', 'acceptPro' => 'yes'])->getStatusCode())->toBe(422);
});

it('updates to a newer major whose Pro the license offers, once accepted', function (): void {
    [$paths, $http, $release, $sessions] = updateFixture();
    FakePro::install($paths);
    $pro = FakeProRelease::build($paths->storage('pro-release'), '9.1.0', $release->secretKey, contract: 9);
    $http->posts['https://licenses.croon.dev/v1/renewals'] = [200, '{"token": null, "domains": []}'];
    $http->posts['https://licenses.croon.dev/v1/pro'] = [200, $pro->offer()];
    $http->answers['https://licenses.croon.dev/files/croon-pro-9.1.0.json'] = $pro->envelope;
    file_put_contents($paths->storage('license.json'), json_encode(['key' => 'CROON-AAAA-BBBB-1234', 'token' => null, 'domains' => [], 'checkedAt' => '2026-11-27 10:00:00', 'error' => null], JSON_THROW_ON_ERROR));

    updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']);
    $status = updateRequest($paths, $http, 'POST', '/api/admin/updates.status', $sessions['admin']);
    $start = static fn(bool $accept): Response => updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '9.0.0', 'acceptPro' => $accept]);

    expect(json($status, 'check.next.pro'))->toBe(['version' => '9.1.0', 'error' => null])
        ->and(json($status, 'check.next.notes'))->toBe('https://example.com/notes/9.0.0')
        ->and(json($start(false), 'reason'))->toBe('pro_needs_update')
        ->and(json($start(false), 'pro'))->toBe('9.1.0');

    $job = json($start(true), 'job');
    assert(is_array($job));

    expect(runUpdate($paths, $http, $sessions['admin'], $job)['state'])->toBe('checked');
});

it('forgets a check made before Pro was loaded', function (): void {
    [$paths, $http, , $sessions] = updateFixture();

    expect(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']), 'check.available.version'))->toBe('9.0.0');

    FakePro::install($paths);

    expect(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.status', $sessions['admin']), 'check'))->toBeNull();
});

it('does not start while a backup is being restored', function (): void {
    [$paths, $http, , $sessions] = updateFixture();
    updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']);
    $backup = (array) json(operation($paths, $sessions['admin'], 'backups.create'), 'job');

    for ($batch = 0; $backup['state'] === 'converting' && $batch < 50; $batch++) {
        $backup = (array) json(operation($paths, $sessions['admin'], 'backups.run', ['id' => $backup['id']]), 'job');
    }

    $file = is_array($backup['report'] ?? null) ? $backup['report']['file'] ?? null : null;
    $restore = operation($paths, $sessions['admin'], 'backups.restore', ['file' => $file]);
    $start = fn(): mixed => json(updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '9.0.0']), 'reason');

    expect($start())->toBe('restore_running');

    operation($paths, $sessions['admin'], 'backups.cancel', ['id' => json($restore, 'job.id')]);

    expect($start())->toBeNull();
});

it('downloads and stages the release, then cancels it', function (): void {
    [$paths, $http, , $sessions] = updateFixture();
    updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']);

    expect(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '8.0.0']), 'reason'))->toBe('version_changed');

    $started = json(updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '9.0.0']), 'job');
    assert(is_array($started));
    $ready = runUpdate($paths, $http, $sessions['admin'], $started);

    expect($ready['state'])->toBe('checked')
        ->and(is_array($ready['report'] ?? null) ? $ready['report']['stage'] ?? null : null)->toBe('ready')
        ->and(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.status', $sessions['admin']), 'job.id'))->toBe($ready['id'])
        ->and(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '9.0.0']), 'reason'))->toBe('update_running');

    $cancelled = updateRequest($paths, $http, 'POST', '/api/admin/updates.cancel', $sessions['admin'], ['id' => $ready['id']]);

    expect(json($cancelled, 'job.state'))->toBe('cancelled')
        ->and(is_dir($paths->storage('update/staging')))->toBeFalse();
});

it('installs a release uploaded by hand, verified like a download', function (): void {
    [$paths, $http, $release, $sessions] = updateFixture();
    $archive = (string) file_get_contents($release->archive);
    $upload = updateRequest($paths, $http, 'POST', '/api/admin/uploads', $sessions['admin'], ['name' => 'croon-9.0.0.zip', 'size' => strlen($archive)]);
    $id = jsonText($upload, 'upload.id');
    $chunk = $paths->storage('chunk');
    file_put_contents($chunk, $archive);
    $request = Request::create('/api/admin/uploads/' . $id, 'POST', ['offset' => '0'], [Authenticator::SESSION_COOKIE => $sessions['admin']], ['chunk' => new Symfony\Component\HttpFoundation\File\UploadedFile($chunk, 'chunk', null, null, true)]);
    (new Application(new Container($paths, http: $http, packages: testContainerPackages())))->handle($request);

    $wrongKey = FakeRelease::build($paths->storage('other'), '9.0.0', ['index.php' => 'x'])->envelope;

    expect(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.upload', $sessions['admin'], ['upload' => $id, 'manifest' => $wrongKey]), 'reason'))->toBe('signature_invalid');

    $job = json(updateRequest($paths, $http, 'POST', '/api/admin/updates.upload', $sessions['admin'], ['upload' => $id, 'manifest' => $release->envelope]), 'job');
    assert(is_array($job));

    expect(runUpdate($paths, $http, $sessions['admin'], $job)['state'])->toBe('checked')
        ->and($http->requests)->toBe([]);
});

it('replaces the code in maintenance mode, holding back sites until the new version finishes', function (): void {
    [$paths, $http, , $sessions] = updateFixture();
    file_put_contents($paths->root . '/index.php', "<?php // installed\n");
    updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']);
    $started = json(updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '9.0.0']), 'job');
    assert(is_array($started));
    $ready = runUpdate($paths, $http, $sessions['admin'], $started);
    $confirmed = json(updateRequest($paths, $http, 'POST', '/api/admin/updates.confirm', $sessions['admin'], ['id' => $ready['id']]), 'job');
    assert(is_array($confirmed));

    // This process still runs the installed version, so the job waits for the new one.
    $swapped = runUpdate($paths, $http, $sessions['admin'], $confirmed);

    expect($swapped['error'])->toBe('old_code_running')
        ->and(file_get_contents($paths->root . '/index.php'))->toBe("<?php // 9.0.0\n");

    $content = updateRequest($paths, $http, 'GET', '/api/content');

    expect($content->getStatusCode())->toBe(503)
        ->and($content->headers->get('Retry-After'))->toBe('30')
        ->and($content->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($content->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and(json($content, 'reason'))->toBe('maintenance')
        ->and(updateRequest($paths, $http, 'POST', '/api/admin/records.list', $sessions['admin'], ['model' => 'x'])->getStatusCode())->toBe(503)
        ->and(json(updateRequest($paths, $http, 'GET', '/api/health'), 'maintenance'))->toBeTrue()
        ->and(json(updateRequest($paths, $http, 'POST', '/api/admin/me.get', $sessions['admin']), 'email'))->toBe('admin@example.com')
        ->and(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.status', $sessions['admin']), 'maintenance'))->toBe('update')
        ->and(json(updateRequest($paths, $http, 'POST', '/api/admin/updates.cancel', $sessions['admin'], ['id' => $ready['id']]), 'reason'))->toBe('swapping');
});

it('logs the swap and keeps what it replaced for a rollback', function (): void {
    [$paths, $http, , $sessions] = updateFixture();
    updateRequest($paths, $http, 'POST', '/api/admin/updates.check', $sessions['admin']);
    $started = json(updateRequest($paths, $http, 'POST', '/api/admin/updates.start', $sessions['admin'], ['version' => '9.0.0']), 'job');
    assert(is_array($started));
    $ready = runUpdate($paths, $http, $sessions['admin'], $started);
    updateRequest($paths, $http, 'POST', '/api/admin/updates.confirm', $sessions['admin'], ['id' => $ready['id']]);
    updateRequest($paths, $http, 'POST', '/api/admin/updates.run', $sessions['admin'], ['id' => $ready['id']]);

    $status = updateRequest($paths, $http, 'POST', '/api/admin/updates.status', $sessions['admin']);
    $connection = (new Container($paths))->connection();
    $logged = $connection->fetchAll('SELECT outcome FROM ' . $connection->table('operation_log') . " WHERE operation = 'updates.run'");

    expect(json($status, 'rollback'))->toBe(['from' => Application::VERSION, 'to' => '9.0.0'])
        ->and(array_column($logged, 'outcome'))->toBe(['succeeded']);
})->skip(fn(): bool => ! ReleaseManifest::isVersion(Application::VERSION), 'needs a semver version');
