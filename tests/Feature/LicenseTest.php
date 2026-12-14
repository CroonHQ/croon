<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Auth\Authenticator;
use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\UpdateConfig;
use Croon\Container;
use Croon\Paths;
use Croon\Tests\Support\FakeHttp;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const LICENSE_SERVICE = 'https://licenses.example.com';
const ACTIVATIONS = LICENSE_SERVICE . '/v1/activations';
const RENEWALS = LICENSE_SERVICE . '/v1/renewals';
const PRO_KEY = 'CROON-AAAA-BBBB-CCCC-1234';

/**
 * An installation that activates keys with a fake license service, with
 * an admin and a developer signed in.
 *
 * @return array{Paths, FakeHttp, array{admin: string, developer: string}}
 */
function licenseFixture(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, new UpdateConfig(licenses: LICENSE_SERVICE)));
    $http = new FakeHttp();
    $http->posts[ACTIVATIONS] = [200, json_encode(['token' => 'payload.signature', 'domains' => ['shop.example']], JSON_THROW_ON_ERROR)];
    $http->posts[RENEWALS] = $http->posts[ACTIVATIONS];

    createUser($paths, Role::Admin, 'admin@example.com');
    createUser($paths, Role::Developer, 'dev@example.com');

    return [$paths, $http, ['admin' => signIn($paths, 'admin@example.com'), 'developer' => signIn($paths, 'dev@example.com')]];
}

/**
 * Runs an admin operation at `https://shop.example` with `$http` as the
 * installation's outbound client.
 *
 * @param  array<string, mixed>  $input
 */
function licenseCall(Paths $paths, FakeHttp $http, string $session, string $operation, array $input = []): Response
{
    $request = Request::create('https://shop.example/api/admin/' . $operation, 'POST', cookies: [Authenticator::SESSION_COOKIE => $session], content: json_encode((object) $input, JSON_THROW_ON_ERROR));
    $request->headers->set('Content-Type', 'application/json');

    return (new Application(new Container($paths, http: $http, packages: testContainerPackages())))->handle($request);
}

/**
 * @return array<string, mixed>
 */
function keptLicense(Paths $paths): array
{
    $data = json_decode((string) file_get_contents($paths->storage('license.json')), true, 8, JSON_THROW_ON_ERROR);

    return is_array($data) ? array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY) : [];
}

it('activates a key for the domain the panel was opened at and keeps it with its token', function (): void {
    [$paths, $http, $sessions] = licenseFixture();

    $response = licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => PRO_KEY]);

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'license'))->toMatchArray(['key' => '…1234', 'activated' => true, 'domains' => ['shop.example'], 'error' => null])
        ->and($http->posted)->toBe([[ACTIVATIONS, ['key' => PRO_KEY, 'host' => 'shop.example']]])
        ->and(keptLicense($paths))->toMatchArray(['key' => PRO_KEY, 'token' => 'payload.signature', 'domains' => ['shop.example']])
        ->and(json(licenseCall($paths, $http, $sessions['admin'], 'license.get'), 'license.key'))->toBe('…1234');
});

it('never keeps the key in the operation log', function (): void {
    [$paths, $http, $sessions] = licenseFixture();

    licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => PRO_KEY]);

    expect(json_encode(testContainer($paths)->operationLog()->latest(10), JSON_THROW_ON_ERROR))->not->toContain(PRO_KEY);
});

it('refuses a key the service refuses, and keeps the key kept before', function (): void {
    [$paths, $http, $sessions] = licenseFixture();
    licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => PRO_KEY]);
    $http->posts[ACTIVATIONS] = [403, '{"error": "domains_full"}'];

    $response = licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => 'CROON-OTHER-9999']);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors.key'))->toBe('domains_full')
        ->and(keptLicense($paths)['key'])->toBe(PRO_KEY);
});

it('says when the license service cannot be reached', function (?int $status, string $reason): void {
    [$paths, $http, $sessions] = licenseFixture();

    if ($status === null) {
        $http->unreachable[] = ACTIVATIONS;
    } else {
        $http->posts[ACTIVATIONS] = [$status, 'Bad gateway'];
    }

    $response = licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => PRO_KEY]);

    expect($response->getStatusCode())->toBe(409)
        ->and(json($response, 'reason'))->toBe($reason)
        ->and(is_file($paths->storage('license.json')))->toBeFalse();
})->with([
    'no answer' => [null, 'license_unreachable'],
    'a server error' => [502, 'license_unavailable'],
    'a rate limit' => [429, 'license_unavailable'],
    'a page that is not the service' => [404, 'license_unavailable'],
]);

it('refuses a key that is not one', function (string $key, string $error): void {
    [$paths, $http, $sessions] = licenseFixture();

    $response = licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => $key]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors.key'))->toBe($error)
        ->and($http->posted)->toBe([]);
})->with([
    'empty' => ['', 'required'],
    'too short to mask' => ['CROON-1', 'invalid'],
    'with spaces' => ['CROON AAAA', 'invalid'],
]);

it('leaves the key to admins', function (): void {
    [$paths, $http, $sessions] = licenseFixture();

    expect(licenseCall($paths, $http, $sessions['developer'], 'license.activate', ['key' => PRO_KEY])->getStatusCode())->toBe(403)
        ->and(licenseCall($paths, $http, $sessions['developer'], 'license.get')->getStatusCode())->toBe(403)
        ->and(licenseCall($paths, $http, $sessions['developer'], 'license.remove')->getStatusCode())->toBe(403);
});

it('forgets the key and its token', function (): void {
    [$paths, $http, $sessions] = licenseFixture();
    licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => PRO_KEY]);

    $response = licenseCall($paths, $http, $sessions['admin'], 'license.remove');

    expect(json($response, 'license'))->toBeNull()
        ->and(is_file($paths->storage('license.json')))->toBeFalse();
});

it('renews the token on the check for updates, never adding the host it runs at', function (): void {
    [$paths, $http, $sessions] = licenseFixture();
    licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => PRO_KEY]);
    $http->posts[RENEWALS] = [200, '{"token": "renewed.signature", "domains": ["shop.example", "staging.shop.example"]}'];

    licenseCall($paths, $http, $sessions['admin'], 'updates.check');

    expect(keptLicense($paths))->toMatchArray(['token' => 'renewed.signature', 'domains' => ['shop.example', 'staging.shop.example'], 'error' => null])
        ->and($http->posted[1])->toBe([RENEWALS, ['key' => PRO_KEY]]);
});

it('keeps the last token while the service does not answer, and drops it once the key is refused', function (): void {
    [$paths, $http, $sessions] = licenseFixture();
    licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => PRO_KEY]);
    $http->unreachable[] = RENEWALS;

    licenseCall($paths, $http, $sessions['admin'], 'updates.check');

    expect(keptLicense($paths))->toMatchArray(['token' => 'payload.signature', 'error' => 'unreachable']);

    $http->unreachable = [];
    $http->posts[RENEWALS] = [403, '{"error": "invalid_key"}'];

    licenseCall($paths, $http, $sessions['admin'], 'updates.check');

    expect(keptLicense($paths))->toMatchArray(['key' => PRO_KEY, 'token' => null, 'domains' => [], 'error' => 'invalid_key'])
        ->and(json(licenseCall($paths, $http, $sessions['admin'], 'license.get'), 'license.activated'))->toBeFalse();
});

it('leaves a key removed or replaced during a check as it was left', function (?string $left, ?string $kept): void {
    [$paths, $http, $sessions] = licenseFixture();
    licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => PRO_KEY]);
    $file = $paths->storage('license.json');
    $http->whilePosting = static function (string $url) use ($file, $left): void {
        if ($url === RENEWALS) {
            $left === null ? unlink($file) : file_put_contents($file, str_replace(PRO_KEY, $left, (string) file_get_contents($file)));
        }
    };

    licenseCall($paths, $http, $sessions['admin'], 'pro.check');

    expect(is_file($file) ? keptLicense($paths)['key'] : null)->toBe($kept);
})->with([
    'removed' => [null, null],
    'replaced' => ['CROON-OTHER-KEY-5678', 'CROON-OTHER-KEY-5678'],
]);

it('asks no license service without a key', function (): void {
    [$paths, $http, $sessions] = licenseFixture();

    licenseCall($paths, $http, $sessions['admin'], 'updates.check');

    expect($http->posted)->toBe([]);
});

it('keeps the token when an answer is not the service\'s refusal', function (int $status, string $body): void {
    [$paths, $http, $sessions] = licenseFixture();
    licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => PRO_KEY]);
    $http->posts[RENEWALS] = [$status, $body];

    licenseCall($paths, $http, $sessions['admin'], 'updates.check');

    expect(keptLicense($paths))->toMatchArray(['token' => 'payload.signature', 'domains' => ['shop.example'], 'error' => 'unavailable']);
})->with([
    'a missing page' => [404, '<html>Not Found</html>'],
    'a proxy refusing' => [403, ''],
    'a timeout' => [408, '{"error": "timeout"}'],
    'an error code out of shape' => [400, '{"error": "Bad Key!"}'],
    'a domain that is not one' => [200, '{"token": "t.s", "domains": ["shop example"]}'],
]);

it('keeps the service\'s refusal when a later check gets no answer', function (): void {
    [$paths, $http, $sessions] = licenseFixture();
    licenseCall($paths, $http, $sessions['admin'], 'license.activate', ['key' => PRO_KEY]);
    $http->posts[RENEWALS] = [403, '{"error": "invalid_key"}'];
    licenseCall($paths, $http, $sessions['admin'], 'updates.check');
    $http->unreachable[] = RENEWALS;

    licenseCall($paths, $http, $sessions['admin'], 'updates.check');

    expect(keptLicense($paths))->toMatchArray(['token' => null, 'error' => 'invalid_key']);
});
