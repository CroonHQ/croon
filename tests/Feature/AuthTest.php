<?php

declare(strict_types=1);

use Croon\Auth\ActorType;
use Croon\Auth\Authenticator;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\PasswordHasher;
use Croon\Users\Role;
use Croon\Users\UserRepository;
use Symfony\Component\HttpFoundation\Response;

/**
 * @param  array<string, string>  $server
 */
function login(string $root, string $password, array $server = []): Response
{
    return request('POST', '/api/auth/login', $root, server: $server, json: json_encode(
        ['email' => 'ADA@example.com ', 'password' => $password],
        JSON_THROW_ON_ERROR,
    ));
}

it('rehashes a password made at another cost when the person signs in', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $user = createUser($paths, Role::Admin);
    $connection = testContainer($paths)->connection();
    $users = new UserRepository($connection, passwords: new PasswordHasher(TEST_PASSWORD_COST + 1));
    $cost = function () use ($connection, $user): mixed {
        $hash = $connection->fetchValue('SELECT password_hash FROM ' . $connection->table('users') . ' WHERE id = :id', ['id' => $user->id]);

        return is_string($hash) ? password_get_info($hash)['options'] : null;
    };

    expect($cost())->toBe(['cost' => TEST_PASSWORD_COST])
        ->and($users->findByCredentials('ada@example.com', TEST_PASSWORD)?->id)->toBe($user->id)
        ->and($cost())->toBe(['cost' => TEST_PASSWORD_COST + 1]);
});

it('signs a person in with a secure session cookie', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    $response = login($paths->root, TEST_PASSWORD);
    $cookie = $response->headers->getCookies()[0] ?? null;

    expect($response->getStatusCode())->toBe(200)
        ->and(body($response))->toMatchArray(['type' => 'user', 'role' => 'admin', 'readOnly' => false])
        ->and($cookie?->getName())->toBe(Authenticator::SESSION_COOKIE)
        ->and($cookie?->isHttpOnly())->toBeTrue()
        ->and($cookie?->getSameSite())->toBe('strict')
        ->and($cookie?->getPath())->toBe('/');
});

it('refuses a wrong password or an unknown email alike', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    $wrongPassword = login($paths->root, 'not the password');
    $unknownEmail = request('POST', '/api/auth/login', $paths->root, json: '{"email":"nobody@example.com","password":"x"}');

    expect($wrongPassword->getStatusCode())->toBe(401)
        ->and($unknownEmail->getStatusCode())->toBe(401)
        ->and(body($unknownEmail)['detail'] ?? null)->toBe(body($wrongPassword)['detail'] ?? null);
});

it('throttles repeated failures, even with the right password afterwards', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    foreach (range(1, 5) as $attempt) {
        login($paths->root, 'not the password');
    }

    $response = login($paths->root, TEST_PASSWORD);

    expect($response->getStatusCode())->toBe(429)
        ->and(body($response)['retryAfter'] ?? 0)->toBeGreaterThan(0);
});

it('refuses sign-in requests from other sites', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    expect(login($paths->root, TEST_PASSWORD, ['HTTP_ORIGIN' => 'https://evil.example'])->getStatusCode())->toBe(403)
        ->and(login($paths->root, TEST_PASSWORD, ['HTTP_SEC_FETCH_SITE' => 'cross-site'])->getStatusCode())->toBe(403)
        ->and(login($paths->root, TEST_PASSWORD, ['HTTP_ORIGIN' => 'http://localhost'])->getStatusCode())->toBe(200);
});

it('ends the session on sign-out', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);

    $response = request('POST', '/api/auth/logout', $paths->root, cookies: [Authenticator::SESSION_COOKIE => $session]);

    expect($response->getStatusCode())->toBe(204)
        ->and(($response->headers->getCookies()[0] ?? null)?->isCleared())->toBeTrue()
        ->and(operation($paths, $session, 'me.get')->getStatusCode())->toBe(401);
});

it('is unavailable before installing', function (): void {
    expect(login(TemporaryInstallation::create()->root, TEST_PASSWORD)->getStatusCode())->toBe(503);
});

it('gives an API token the current role of the person who created it, and a person none', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $admin = signIn($paths);
    $developer = createUser($paths, Role::Developer, 'grace@example.com');
    $tokenId = jsonText(operation($paths, signIn($paths, 'grace@example.com'), 'tokens.create', ['name' => 'Agent', 'role' => 'editor']), 'token.id');
    $token = static fn() => testContainer($paths)->authenticator()->actor(ActorType::Token, $tokenId);

    expect($token()?->role)->toBe('editor')
        ->and($token()?->creatorRole)->toBe('developer')
        ->and(testContainer($paths)->authenticator()->actor(ActorType::User, $developer->id)?->creatorRole)->toBeNull();

    operation($paths, $admin, 'users.updateRole', ['id' => $developer->id, 'role' => 'editor']);

    expect($token()?->creatorRole)->toBe('editor');
});
