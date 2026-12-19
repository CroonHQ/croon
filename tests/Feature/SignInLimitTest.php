<?php

declare(strict_types=1);

use Croon\Paths;
use Croon\Tests\Support\TeamPackage;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

const RECOVERY_CODE = 'RCVR-7K2M-QX9P-W4TZ';

/**
 * Croon Community lets one person sign in (`SignInLimit`): these tests run
 * without the team the other tests have (`testTeam()`).
 */
function signInAttempt(Paths $paths, string $email): Response
{
    return request('POST', '/api/auth/login', $paths->root, json: json_encode(['email' => $email, 'password' => TEST_PASSWORD], JSON_THROW_ON_ERROR));
}

function recoveryRequest(Paths $paths, ?string $password = null, string $code = RECOVERY_CODE): Response
{
    return $password === null
        ? request('GET', '/api/auth/recover', $paths->root)
        : request('POST', '/api/auth/recover', $paths->root, json: json_encode(['code' => $code, 'password' => $password], JSON_THROW_ON_ERROR));
}

it('lets only the oldest active admin sign in without a team, and everyone with one', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin, 'ada@example.com');
    createUser($paths, Role::Admin, 'grace@example.com');
    createUser($paths, Role::Editor, 'linus@example.com');
    testTeam(false);

    expect(signInAttempt($paths, 'ada@example.com')->getStatusCode())->toBe(200)
        ->and(json(signInAttempt($paths, 'grace@example.com'), 'reason'))->toBe('suspended')
        ->and(signInAttempt($paths, 'linus@example.com')->getStatusCode())->toBe(403);

    testPackages([new TeamPackage(allowed: false)]);

    expect(json(signInAttempt($paths, 'grace@example.com'), 'reason'))->toBe('suspended');

    testPackages([new TeamPackage()]);

    expect(signInAttempt($paths, 'grace@example.com')->getStatusCode())->toBe(200)
        ->and(signInAttempt($paths, 'linus@example.com')->getStatusCode())->toBe(200);
});

it('lets the next admin in once the oldest is no longer active', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $ada = createUser($paths, Role::Admin, 'ada@example.com');
    createUser($paths, Role::Admin, 'grace@example.com');
    testContainer($paths)->users()->setStatus($ada->id, Croon\Users\UserStatus::Deactivated);
    testTeam(false);

    expect(signInAttempt($paths, 'grace@example.com')->getStatusCode())->toBe(200);
});

it('lets in the administrator the installer created before older ones a package brought', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin, 'ada@example.com');
    $grace = createUser($paths, Role::Admin, 'grace@example.com');
    $container = testContainer($paths);
    (new Croon\Database\SettingsTable($container->connection(), $container->clock))->write(Croon\Users\SignInLimit::OWNER_SETTING, $grace->id, $grace->id);
    testTeam(false);

    expect(signInAttempt($paths, 'grace@example.com')->getStatusCode())->toBe(200)
        ->and(json(signInAttempt($paths, 'ada@example.com'), 'reason'))->toBe('suspended');

    $container->users()->setStatus($grace->id, Croon\Users\UserStatus::Deactivated);

    expect(signInAttempt($paths, 'ada@example.com')->getStatusCode())->toBe(200);
});

it('ends the sessions of people a team let in once there is none', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    createUser($paths, Role::Developer, 'grace@example.com');
    $admin = signIn($paths);
    $developer = signIn($paths, 'grace@example.com');
    testTeam(false);

    expect(operation($paths, $developer, 'me.get')->getStatusCode())->toBe(401)
        ->and(operation($paths, $admin, 'me.get')->getStatusCode())->toBe(200);

    testTeam(true);

    expect(operation($paths, $developer, 'me.get')->getStatusCode())->toBe(200);
});

it('lists suspended people for the admin, who may delete them but add no one', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $grace = createUser($paths, Role::Editor, 'grace@example.com');
    $admin = signIn($paths);
    testTeam(false);
    $list = operation($paths, $admin, 'users.list');

    expect(json($list, 'team'))->toBeFalse()
        ->and(json($list, 'users.0.suspended'))->toBeFalse()
        ->and(json($list, 'users.1'))->toMatchArray(['id' => $grace->id, 'status' => 'active', 'suspended' => true])
        ->and(operation($paths, $admin, 'users.invite', ['email' => 'linus@example.com', 'role' => 'editor'])->getStatusCode())->toBe(404)
        ->and(operation($paths, $admin, 'roles.create', ['name' => 'Writers'])->getStatusCode())->toBe(404)
        ->and(operation($paths, $admin, 'users.delete', ['id' => $grace->id])->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $admin, 'users.list'), 'users'))->toHaveCount(1);

    testTeam(true);

    expect(json(operation($paths, $admin, 'users.list'), 'team'))->toBeTrue();
});

it('refuses to add people or give access through a team that is not allowed', function (string $name, array $input): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $grace = createUser($paths, Role::Editor, 'grace@example.com');
    $admin = signIn($paths);
    testTeam(false);
    testPackages([new TeamPackage(allowed: false)]);

    /** @var array<string, mixed> $body */
    $body = ['id' => $grace->id, ...$input];

    expect(json(operation($paths, $admin, $name, $body), 'reason'))->toBe('team_required');
})->with([
    ['users.invite', ['email' => 'linus@example.com', 'role' => 'editor']],
    ['users.reinvite', []],
    ['users.createResetLink', []],
    ['users.updateRole', ['role' => 'developer']],
    ['users.reactivate', []],
    ['roles.create', ['name' => 'Writers', 'permissions' => []]],
    ['roles.update', ['name' => 'Writers', 'permissions' => []]],
]);

it('gives new API tokens and agents only the admin role without a team', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $admin = signIn($paths);
    testTeam(false);

    expect(json(operation($paths, $admin, 'tokens.create', ['name' => 'Agent', 'role' => 'editor']), 'errors'))->toBe(['role' => 'pro_required'])
        ->and(operation($paths, $admin, 'tokens.create', ['name' => 'Agent', 'role' => 'admin', 'readOnly' => true])->getStatusCode())->toBe(200);
});

it('keeps invitation links waiting while only one person signs in', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $admin = signIn($paths);
    $secret = jsonText(operation($paths, $admin, 'users.invite', ['email' => 'grace@example.com', 'role' => 'editor']), 'link.secret');
    $accept = static fn(): Response => request('POST', "/api/auth/links/{$secret}", $paths->root, json: json_encode(['name' => 'Grace', 'password' => TEST_PASSWORD], JSON_THROW_ON_ERROR));
    testTeam(false);

    expect(json(request('GET', "/api/auth/links/{$secret}", $paths->root), 'reason'))->toBe('suspended')
        ->and(json($accept(), 'reason'))->toBe('suspended');

    testTeam(true);

    expect($accept()->getStatusCode())->toBe(200);
});

it('keeps a reset link of a suspended person unused', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $grace = createUser($paths, Role::Editor, 'grace@example.com');
    $secret = jsonText(operation($paths, signIn($paths), 'users.createResetLink', ['id' => $grace->id]), 'link.secret');
    testTeam(false);

    expect(json(request('POST', "/api/auth/links/{$secret}", $paths->root, json: json_encode(['password' => 'a new long password'], JSON_THROW_ON_ERROR)), 'reason'))->toBe('suspended');

    testTeam(true);

    expect(request('POST', "/api/auth/links/{$secret}", $paths->root, json: json_encode(['password' => 'a new long password'], JSON_THROW_ON_ERROR))->getStatusCode())->toBe(200);
});

it('lets whoever writes a code in storage/recover choose the admin\'s password, within the hour', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    createUser($paths, Role::Admin, 'grace@example.com');
    $before = signIn($paths);
    testTeam(false);
    $file = $paths->storage('recover');

    expect(json(recoveryRequest($paths), 'open'))->toBeFalse()
        ->and(recoveryRequest($paths, 'a new long password')->getStatusCode())->toBe(404);

    file_put_contents($file, '');

    expect(json(recoveryRequest($paths), 'open'))->toBeFalse();

    file_put_contents($file, RECOVERY_CODE . "\n");
    touch($file, time() - 3601);

    expect(json(recoveryRequest($paths), 'open'))->toBeFalse()
        ->and(recoveryRequest($paths, 'a new long password')->getStatusCode())->toBe(404);

    touch($file);

    expect(json(recoveryRequest($paths), 'open'))->toBeTrue()
        ->and(json(recoveryRequest($paths, 'a new long password', 'RCVR-0000-0000-0000'), 'errors'))->toBe(['code' => 'invalid'])
        ->and(json(recoveryRequest($paths, 'short'), 'errors'))->toBe(['password' => 'too_short']);

    $recovered = recoveryRequest($paths, 'a new long password', ' ' . RECOVERY_CODE . ' ');
    $session = '';

    foreach ($recovered->headers->getCookies() as $cookie) {
        $session = $cookie->getName() === Croon\Auth\Authenticator::SESSION_COOKIE ? (string) $cookie->getValue() : $session;
    }

    expect($recovered->getStatusCode())->toBe(200)
        ->and(json($recovered, 'email'))->toBe('ada@example.com')
        ->and(is_file($file))->toBeFalse()
        ->and(json(recoveryRequest($paths), 'open'))->toBeFalse()
        ->and(operation($paths, $before, 'me.get')->getStatusCode())->toBe(401)
        ->and(json(operation($paths, $session, 'operations.list', ['limit' => 1]), 'entries.0.operation'))->toBe('auth.recover')
        ->and(request('POST', '/api/auth/login', $paths->root, json: json_encode(['email' => 'ada@example.com', 'password' => 'a new long password'], JSON_THROW_ON_ERROR))->getStatusCode())->toBe(200);
});

it('stops an address that keeps sending wrong recovery codes', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    file_put_contents($paths->storage('recover'), RECOVERY_CODE);

    foreach (range(1, Croon\Http\Controller\RecoveryController::MAXIMUM_WRONG_CODES) as $attempt) {
        recoveryRequest($paths, 'a new long password', "wrong code number {$attempt}");
    }

    $refused = recoveryRequest($paths, 'a new long password');

    expect($refused->getStatusCode())->toBe(429)
        ->and(json($refused, 'retryAfter'))->toBeInt()
        ->and(is_file($paths->storage('recover')))->toBeTrue();
});

it('counts the wrong recovery codes of one IPv6 network together', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    file_put_contents($paths->storage('recover'), RECOVERY_CODE);
    $send = static fn(string $address): Response => request('POST', '/api/auth/recover', $paths->root, ['REMOTE_ADDR' => $address], json_encode(['code' => 'a wrong recovery code', 'password' => 'a new long password'], JSON_THROW_ON_ERROR));

    foreach (range(1, Croon\Http\Controller\RecoveryController::MAXIMUM_WRONG_CODES) as $attempt) {
        $send('2001:db8:1:2::' . $attempt);
    }

    expect($send('2001:db8:1:2::ffff')->getStatusCode())->toBe(429)
        ->and($send('2001:db8:1:3::1')->getStatusCode())->toBe(422);
});

it('refuses recovery from another site', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    file_put_contents($paths->storage('recover'), RECOVERY_CODE);

    expect(request('POST', '/api/auth/recover', $paths->root, server: ['HTTP_ORIGIN' => 'https://evil.example'], json: json_encode(['code' => RECOVERY_CODE, 'password' => 'a new long password'], JSON_THROW_ON_ERROR))->getStatusCode())->toBe(403)
        ->and(is_file($paths->storage('recover')))->toBeTrue();
});
