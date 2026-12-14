<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Auth\Authenticator;
use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\UpdateConfig;
use Croon\Container;
use Croon\Extension\Contract;
use Croon\Jobs\JobState;
use Croon\Paths;
use Croon\Tests\Support\FakeHttp;
use Croon\Tests\Support\FakeProRelease;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Update\ProChecker;
use Croon\Update\ReleaseInstaller;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const PRO_SERVICE = 'https://licenses.example.com';

/**
 * An installation with a kept Pro key, a fake license service that offers
 * the releases `offer()` sets, and an admin and a developer signed in. The
 * releases are signed with a key the installation trusts.
 *
 * @return array{Paths, FakeHttp, non-empty-string, array{admin: string, developer: string}}
 */
function proFixture(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    $secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, new UpdateConfig(keys: [base64_encode(sodium_crypto_sign_publickey_from_secretkey($secretKey))], licenses: PRO_SERVICE)));
    file_put_contents($paths->storage('license.json'), json_encode(['key' => 'CROON-AAAA-BBBB-1234', 'token' => null, 'domains' => [], 'checkedAt' => '2026-11-27 10:00:00', 'error' => null], JSON_THROW_ON_ERROR));
    $http = new FakeHttp();
    $http->posts[PRO_SERVICE . '/v1/renewals'] = [200, '{"token": null, "domains": []}'];

    createUser($paths, Role::Admin, 'admin@example.com');
    createUser($paths, Role::Developer, 'dev@example.com');

    return [$paths, $http, $secretKey, ['admin' => signIn($paths, 'admin@example.com'), 'developer' => signIn($paths, 'dev@example.com')]];
}

/**
 * Makes the fake license service offer `$release`.
 */
function offer(FakeHttp $http, FakeProRelease $release): void
{
    $http->posts[PRO_SERVICE . '/v1/pro'] = [200, $release->offer()];
    $http->answers[PRO_SERVICE . '/files/croon-pro-' . $release->manifest->version . '.json'] = $release->envelope;
    $http->answers[PRO_SERVICE . '/files/' . basename($release->archive)] = (string) file_get_contents($release->archive);
}

/**
 * @param  array<string, mixed>  $input
 */
function proCall(Paths $paths, FakeHttp $http, string $session, string $operation, array $input = []): Response
{
    $request = Request::create('https://shop.example/api/admin/' . $operation, 'POST', cookies: [Authenticator::SESSION_COOKIE => $session], content: json_encode((object) $input, JSON_THROW_ON_ERROR));
    $request->headers->set('Content-Type', 'application/json');

    return (new Application(new Container($paths, http: $http, packages: testContainerPackages())))->handle($request);
}

/**
 * Checks, starts, and runs a Pro install to its end, and returns the job.
 *
 * @return array<mixed>
 */
function installPro(Paths $paths, FakeHttp $http, string $session, string $version): array
{
    proCall($paths, $http, $session, 'pro.check');
    $job = json(proCall($paths, $http, $session, 'pro.install', ['version' => $version]), 'job');

    for ($batch = 0; is_array($job) && in_array($job['state'] ?? null, ['checking', 'converting'], true) && ($job['error'] ?? null) === null && $batch < 50; $batch++) {
        $job = json(proCall($paths, $http, $session, 'pro.run', ['id' => $job['id'] ?? '']), 'job');
    }

    return is_array($job) ? $job : [];
}

it('offers the Pro release the key offers for this Croon', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));

    $response = proCall($paths, $http, $sessions['admin'], 'pro.check');

    expect(json($response, 'check'))->toMatchArray(['error' => null, 'latest' => '1.0.0'])
        ->and(json($response, 'check.available.version'))->toBe('1.0.0')
        ->and($http->posted[1])->toBe([PRO_SERVICE . '/v1/pro', ['key' => 'CROON-AAAA-BBBB-1234', 'contract' => Contract::version()]])
        ->and(json(proCall($paths, $http, $sessions['admin'], 'pro.status'), 'check.latest'))->toBe('1.0.0');
});

it('renews the activation with the check for Pro, so a cancelled key stops counting as activated', function (): void {
    [$paths, $http, , $sessions] = proFixture();
    $license = static fn(): mixed => json(proCall($paths, $http, $sessions['admin'], 'license.get'), 'license');

    $http->posts[PRO_SERVICE . '/v1/renewals'] = [200, '{"token": "payload.signature", "domains": ["shop.example"]}'];
    proCall($paths, $http, $sessions['admin'], 'pro.check');
    $renewed = $license();

    $http->posts[PRO_SERVICE . '/v1/renewals'] = [403, '{"error": "invalid_key"}'];
    $http->posts[PRO_SERVICE . '/v1/pro'] = [403, '{"error": "invalid_key"}'];
    $check = json(proCall($paths, $http, $sessions['admin'], 'pro.check'), 'check.error');

    expect($renewed)->toMatchArray(['activated' => true, 'domains' => ['shop.example'], 'error' => null])
        ->and($check)->toBe('invalid_key')
        ->and($license())->toMatchArray(['activated' => false, 'domains' => [], 'error' => 'invalid_key']);
});

it('asks for the new contract\'s Pro after an update to it, forgetting the check made before', function (): void {
    [$paths, $http, $secretKey] = proFixture();
    $container = new Container($paths, http: $http);
    $as = static fn(string $version): ProChecker => new ProChecker($http, $container->releaseSignature(), $container->proUpdateStore(), $container->licenseService(), $container->proLicense(), $version);
    $now = new DateTimeImmutable();
    offer($http, FakeProRelease::build($paths->storage('releases'), '0.9.0', $secretKey, contract: 0));

    expect($as('0.5.13')->check($now)->manifest?->version)->toBe('0.9.0')
        ->and($as('0.5.14')->last($now)?->manifest?->version)->toBe('0.9.0')
        ->and($as('1.0.0')->last($now))->toBeNull();

    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey, contract: 1));

    expect($as('1.0.0')->check($now)->manifest?->version)->toBe('1.0.0')
        ->and(end($http->posted))->toBe([PRO_SERVICE . '/v1/pro', ['key' => 'CROON-AAAA-BBBB-1234', 'contract' => 1]])
        ->and($as('1.0.0')->last($now)?->manifest?->version)->toBe('1.0.0');
});

it('installs Pro, which loads on the next request', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));

    $job = installPro($paths, $http, $sessions['admin'], '1.0.0');

    expect($job)->toMatchArray(['state' => 'done', 'error' => null])
        ->and(is_file($paths->pro('manifest.json')))->toBeTrue()
        ->and(json(proCall($paths, $http, $sessions['admin'], 'pro.status'), 'installed'))->toMatchArray(['loaded' => true, 'version' => '1.0.0'])
        ->and(json(proCall($paths, $http, $sessions['admin'], 'pro.status'), 'check.available'))->toBeNull();
});

it('updates Pro and keeps the one it replaced until the next install', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));
    installPro($paths, $http, $sessions['admin'], '1.0.0');
    $newer = FakeProRelease::build($paths->storage('releases'), '1.1.0', $secretKey);
    offer($http, $newer);

    $job = installPro($paths, $http, $sessions['admin'], '1.1.0');

    expect($job)->toMatchArray(['state' => 'done', 'error' => null])
        ->and(json(proCall($paths, $http, $sessions['admin'], 'pro.status'), 'installed.version'))->toBe('1.1.0')
        ->and(is_file($paths->storage('pro-update/previous/manifest.json')))->toBeTrue();
});

it('refuses to install the Pro already installed', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));
    installPro($paths, $http, $sessions['admin'], '1.0.0');

    $response = proCall($paths, $http, $sessions['admin'], 'pro.install', ['version' => '1.0.0']);

    expect($response->getStatusCode())->toBe(409)
        ->and(json($response, 'reason'))->toBe('not_newer');
});

it('leaves pro/ as it was when the release is not one Croon would load', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey, ['contract' => 99]));

    $job = installPro($paths, $http, $sessions['admin'], '1.0.0');

    expect($job)->toMatchArray(['state' => 'failed', 'error' => 'contract_mismatch'])
        ->and(is_dir($paths->pro()))->toBeFalse();
});

it('ends the install when the archive is not the one signed', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    $release = FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey);
    offer($http, $release);
    $http->answers[PRO_SERVICE . '/files/' . basename($release->archive)] = str_repeat('x', $release->manifest->archiveBytes);

    $job = installPro($paths, $http, $sessions['admin'], '1.0.0');

    expect($job)->toMatchArray(['state' => 'failed', 'error' => 'archive_mismatch'])
        ->and(is_dir($paths->pro()))->toBeFalse();
});

it('installs one thing at a time', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));
    proCall($paths, $http, $sessions['admin'], 'pro.check');
    proCall($paths, $http, $sessions['admin'], 'pro.install', ['version' => '1.0.0']);

    $response = proCall($paths, $http, $sessions['admin'], 'pro.install', ['version' => '1.0.0']);

    expect(json($response, 'reason'))->toBe('update_running');
});

it('says why there is nothing to install', function (): void {
    [$paths, $http, , $sessions] = proFixture();
    unlink($paths->storage('license.json'));

    expect(json(proCall($paths, $http, $sessions['admin'], 'pro.check'), 'check.error'))->toBe('no_license')
        ->and(json(proCall($paths, $http, $sessions['admin'], 'pro.install', ['version' => '1.0.0']), 'reason'))->toBe('no_update');
});

it('checks for Pro with the daily check for updates while a key is kept', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));

    $checked = proCall($paths, $http, $sessions['admin'], 'updates.check');

    expect(json(proCall($paths, $http, $sessions['admin'], 'pro.status'), 'check.latest'))->toBe('1.0.0')
        ->and(json($checked, 'proUpdate'))->toBe('1.0.0');
});

it('says with the status of updates which Pro can be installed, until it is', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    $proUpdate = static fn(): mixed => json(proCall($paths, $http, $sessions['admin'], 'updates.status'), 'proUpdate');
    $before = $proUpdate();

    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));
    installPro($paths, $http, $sessions['admin'], '1.0.0');
    $installed = $proUpdate();

    offer($http, FakeProRelease::build($paths->storage('releases'), '1.1.0', $secretKey));
    proCall($paths, $http, $sessions['admin'], 'pro.check');

    expect($before)->toBeNull()
        ->and($installed)->toBeNull()
        ->and($proUpdate())->toBe('1.1.0');

    unlink($paths->storage('license.json'));

    expect($proUpdate())->toBeNull();
});

it('leaves installing Pro to admins', function (): void {
    [$paths, $http, , $sessions] = proFixture();

    foreach (['pro.status', 'pro.check', 'pro.install', 'pro.run', 'pro.cancel'] as $operation) {
        expect(proCall($paths, $http, $sessions['developer'], $operation, ['version' => '1.0.0', 'id' => '019a8b7c-0000-7000-8000-000000000000'])->getStatusCode())->toBe(403);
    }
});

it('cancels an install before it puts Pro in place, and not once it ended', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));
    proCall($paths, $http, $sessions['admin'], 'pro.check');
    $id = jsonText(proCall($paths, $http, $sessions['admin'], 'pro.install', ['version' => '1.0.0']), 'job.id');

    $cancelled = proCall($paths, $http, $sessions['admin'], 'pro.cancel', ['id' => $id]);
    $again = proCall($paths, $http, $sessions['admin'], 'pro.cancel', ['id' => $id]);

    expect(json($cancelled, 'job.state'))->toBe('cancelled')
        ->and(is_dir($paths->storage('pro-update/work')))->toBeFalse()
        ->and($again->getStatusCode())->toBe(409)
        ->and(json($again, 'reason'))->toBe('finished')
        ->and(json(proCall($paths, $http, $sessions['admin'], 'pro.install', ['version' => '1.0.0']), 'job.state'))->toBe('checking');
});

it('keeps Croon updates waiting while Pro installs', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));
    proCall($paths, $http, $sessions['admin'], 'pro.check');
    proCall($paths, $http, $sessions['admin'], 'pro.install', ['version' => '1.0.0']);

    $update = testContainer($paths)->jobs()->create(ReleaseInstaller::KIND, ReleaseInstaller::SUBJECT, JobState::Checking, [], 0, 'someone');

    expect($update)->toBeNull();
});

it('finishes an install whose last batch put Pro in place without saving the job', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    $release = FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey);
    offer($http, $release);
    $job = installPro($paths, $http, $sessions['admin'], '1.0.0');
    $jobs = testContainer($paths)->jobs();
    $stored = $jobs->find(is_string($job['id'] ?? null) ? $job['id'] : '') ?? throw new LogicException('No job.');
    $jobs->save($stored->withState(JobState::Converting)->advanced('0', 0, 1, ['stage' => 'install'] + $stored->report, ['stage' => 'install'] + $stored->data));
    mkdir($paths->storage('pro-update/work'), recursive: true);
    file_put_contents($paths->storage('pro-update/work/manifest.json'), $release->envelope);

    expect(json(proCall($paths, $http, $sessions['admin'], 'pro.run', ['id' => $stored->id]), 'job'))->toMatchArray(['state' => 'done', 'error' => null]);
});

it('does not cancel an install while it puts Pro in place', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));
    proCall($paths, $http, $sessions['admin'], 'pro.check');
    $id = jsonText(proCall($paths, $http, $sessions['admin'], 'pro.install', ['version' => '1.0.0']), 'job.id');
    $jobs = testContainer($paths)->jobs();
    $job = $jobs->find($id) ?? throw new LogicException('No job.');
    $jobs->save($job->advanced('0', 0, 1, $job->report, ['stage' => 'install'] + $job->data));

    $response = proCall($paths, $http, $sessions['admin'], 'pro.cancel', ['id' => $id]);

    expect($response->getStatusCode())->toBe(409)
        ->and(json($response, 'reason'))->toBe('installing');
});

it('forgets the check for Pro when the key changes', function (): void {
    [$paths, $http, $secretKey, $sessions] = proFixture();
    offer($http, FakeProRelease::build($paths->storage('releases'), '1.0.0', $secretKey));
    proCall($paths, $http, $sessions['admin'], 'pro.check');

    proCall($paths, $http, $sessions['admin'], 'license.remove');

    expect(json(proCall($paths, $http, $sessions['admin'], 'pro.status'), 'check'))->toBeNull();
});
