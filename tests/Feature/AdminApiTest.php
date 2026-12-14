<?php

declare(strict_types=1);

use Croon\Auth\Authenticator;
use Croon\Paths;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * Creates a token as `$session` and returns its secret.
 */
function createToken(Paths $paths, string $session, string $role = 'developer', bool $readOnly = false): string
{
    $body = body(operation($paths, $session, 'tokens.create', ['name' => 'Agent', 'role' => $role, 'readOnly' => $readOnly]));

    return is_string($body['secret'] ?? null) ? $body['secret'] : throw new LogicException('No token secret.');
}

it('requires a session or an API token', function (): void {
    $paths = TemporaryInstallation::create(installed: true);

    expect(request('POST', '/api/admin/me.get', $paths->root)->getStatusCode())->toBe(401)
        ->and(operation($paths, 'cr_unknown', 'me.get')->getStatusCode())->toBe(401);
});

it('tells the actor who they are and what they may do', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $user = createUser($paths, Role::Developer);

    expect(body(operation($paths, signIn($paths), 'me.get')))->toBe([
        'type' => 'user',
        'id' => $user->id,
        'name' => 'Test Developer',
        'email' => 'ada@example.com',
        'role' => 'developer',
        'readOnly' => false,
        'permissions' => ['tokens.manage', 'operations.view', 'schema.manage', 'content.manage', 'forms.manage', 'media.manage', 'project.note', 'ai.use', 'deploys.trigger'],
        'scope' => ['models' => null, 'locales' => null, 'forms' => null],
    ]);
});

it('answers unknown operations with 404', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    $session = signIn($paths);

    expect(operation($paths, $session, 'models.explode')->getStatusCode())->toBe(404)
        // Digits reach the engine, so an extension's `acme2.polls3.list` does too.
        ->and(json(operation($paths, $session, 'acme2.polls3.list'), 'detail'))->toBe('This operation does not exist.');
});

it('creates API tokens whose secret works once and is never listed', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);

    $secret = createToken($paths, $session);
    $tokens = body(operation($paths, $session, 'tokens.list'))['tokens'] ?? [];

    expect($secret)->toStartWith('cr_')
        ->and(body(operation($paths, $secret, 'me.get')))->toMatchArray(['type' => 'token', 'name' => 'Agent', 'role' => 'developer'])
        ->and($tokens)->toHaveCount(1)
        ->and(json_encode($tokens))->not->toContain($secret);
});

it('revokes tokens at once', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    $secret = createToken($paths, $session);
    $id = json(operation($paths, $session, 'tokens.list'), 'tokens.0.id');

    expect(operation($paths, $session, 'tokens.revoke', ['id' => $id])->getStatusCode())->toBe(200)
        ->and(operation($paths, $secret, 'me.get')->getStatusCode())->toBe(401)
        ->and(operation($paths, $session, 'tokens.revoke', ['id' => $id])->getStatusCode())->toBe(404);
});

it('enforces permissions on the server', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Editor);

    $response = operation($paths, signIn($paths), 'tokens.list');

    expect($response->getStatusCode())->toBe(403)
        ->and(body($response)['reason'] ?? null)->toBe('forbidden');
});

it('keeps tokens within the access of the person who creates them', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Developer);
    $session = signIn($paths);

    $response = operation($paths, $session, 'tokens.create', ['name' => 'Root', 'role' => 'admin']);

    expect($response->getStatusCode())->toBe(403)
        ->and(body($response)['reason'] ?? null)->toBe('role_too_high');
});

it('does not let tokens create tokens', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $secret = createToken($paths, signIn($paths), 'admin');

    expect(body(operation($paths, $secret, 'tokens.create', ['name' => 'Copy', 'role' => 'editor']))['reason'] ?? null)
        ->toBe('users_only');
});

it('limits read-only tokens to operations that change nothing', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    $secret = createToken($paths, $session, readOnly: true);
    $id = json(operation($paths, $session, 'tokens.list'), 'tokens.0.id');

    expect(operation($paths, $secret, 'tokens.list')->getStatusCode())->toBe(200)
        ->and(body(operation($paths, $secret, 'tokens.revoke', ['id' => $id]))['reason'] ?? null)->toBe('read_only');
});

it('reports every invalid field', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    $response = operation($paths, signIn($paths), 'tokens.create', ['name' => ' ', 'role' => 'boss', 'readOnly' => 'yes']);

    expect($response->getStatusCode())->toBe(422)
        ->and(body($response)['errors'] ?? null)->toBe(['name' => 'required', 'role' => 'invalid', 'readOnly' => 'invalid']);
});

it('logs changes and rejections without secrets', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    $secret = createToken($paths, $session, readOnly: true);
    operation($paths, $secret, 'tokens.revoke', ['id' => '019a8b7c-0000-7000-8000-000000000000']);

    $log = operation($paths, $session, 'operations.list');
    $summary = array_map(
        static fn(int $index): array => [
            json($log, "entries.{$index}.operation"),
            json($log, "entries.{$index}.actor.type"),
            json($log, "entries.{$index}.outcome"),
        ],
        [0, 1, 2],
    );

    expect($summary)->toBe([
        ['tokens.revoke', 'token', 'rejected'],
        ['tokens.create', 'user', 'succeeded'],
        ['auth.sign_in', 'user', 'succeeded'],
    ])
        ->and(json($log, 'entries.3'))->toBeNull()
        ->and(json($log, 'entries.1.input'))->toBe(['name' => 'Agent', 'role' => 'developer', 'readOnly' => true])
        ->and($log->getContent())->not->toContain($secret);
});

it('pages through the operation log', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    createToken($paths, $session);
    createToken($paths, $session);

    $first = body(operation($paths, $session, 'operations.list', ['limit' => 2]));
    $second = body(operation($paths, $session, 'operations.list', ['limit' => 2, 'before' => $first['next']]));

    expect($first['entries'])->toHaveCount(2)
        ->and($second['entries'])->toHaveCount(1)
        ->and($second['next'])->toBeNull();
});

it('refuses session requests from other sites', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    $response = request('POST', '/api/admin/me.get', $paths->root, server: ['HTTP_ORIGIN' => 'https://evil.example'], json: '{}', cookies: [
        Authenticator::SESSION_COOKIE => signIn($paths),
    ]);

    expect($response->getStatusCode())->toBe(403);
});

it('never falls back to the session cookie when an Authorization header is sent', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    $response = request('POST', '/api/admin/me.get', $paths->root, server: ['HTTP_AUTHORIZATION' => 'Basic dXNlcjpwYXNz'], cookies: [
        Authenticator::SESSION_COOKIE => signIn($paths),
    ]);

    expect($response->getStatusCode())->toBe(401);
});

it('renews the session cookie on use', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);

    $cookie = operation($paths, $session, 'me.get')->headers->getCookies()[0] ?? null;

    expect($cookie?->getValue())->toBe($session)
        ->and($cookie?->getExpiresTime())->toBeGreaterThan(time() + 13 * 86400);
});

it('keeps lower roles from revoking tokens with more access', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    createToken($paths, signIn($paths), 'admin');
    createUser($paths, Role::Developer, 'dev@example.com');
    $developer = signIn($paths, 'dev@example.com');
    $id = json(operation($paths, $developer, 'tokens.list'), 'tokens.0.id');

    expect(json(operation($paths, $developer, 'tokens.revoke', ['id' => $id]), 'reason'))->toBe('role_too_high');
});
