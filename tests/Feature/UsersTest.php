<?php

declare(strict_types=1);

use Croon\Auth\Authenticator;
use Croon\Auth\LoginThrottle;
use Croon\Config\DatabaseConfig;
use Croon\Container;
use Croon\Database\Connection;
use Croon\Database\Migration;
use Croon\Database\Migrations\AddUserAccounts;
use Croon\Database\Migrations\Migrations;
use Croon\Database\Migrator;
use Croon\Jobs\JobState;
use Croon\Paths;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\PasswordHasher;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

const NEW_PASSWORD = 'a much longer passphrase';

/**
 * An installation with an admin (`ada@example.com`), signed in.
 *
 * @return array{0: Paths, 1: string} the installation and the admin's session
 */
function peopleFixture(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    return [$paths, signIn($paths)];
}

/**
 * Invites someone as `$session` and returns the answer's user ID and link secret.
 *
 * @return array{0: string, 1: string}
 */
function invite(Paths $paths, string $session, string $email = 'grace@example.com', string $role = 'editor'): array
{
    $response = operation($paths, $session, 'users.invite', ['email' => $email, 'name' => 'Grace', 'role' => $role]);
    $id = json($response, 'user.id');
    $secret = json($response, 'link.secret');

    return is_string($id) && is_string($secret) ? [$id, $secret] : throw new LogicException('users.invite failed: ' . $response->getContent());
}

/**
 * Opens (`GET`) or uses (`POST` with `$input`) a one-time account link.
 *
 * @param  array<string, mixed>|null  $input
 */
function accountLink(Paths $paths, string $secret, ?array $input = null): Response
{
    return $input === null
        ? request('GET', "/api/auth/links/{$secret}", $paths->root)
        : request('POST', "/api/auth/links/{$secret}", $paths->root, json: json_encode($input, JSON_THROW_ON_ERROR));
}

function signInWith(Paths $paths, string $email, string $password): Response
{
    return request('POST', '/api/auth/login', $paths->root, json: json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR));
}

function sessionCookie(Response $response): string
{
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getName() === Authenticator::SESSION_COOKIE) {
            return (string) $cookie->getValue();
        }
    }

    throw new LogicException('No session cookie: ' . $response->getContent());
}

it('invites people with a link that works once and signs them in', function (): void {
    [$paths, $admin] = peopleFixture();

    $invited = operation($paths, $admin, 'users.invite', ['email' => ' Grace@Example.com ', 'role' => 'editor']);
    $secret = jsonText($invited, 'link.secret');

    expect($invited->getStatusCode())->toBe(200)
        ->and(json($invited, 'user'))->toMatchArray(['email' => 'grace@example.com', 'name' => '', 'role' => 'editor', 'status' => 'invited', 'lastSignInAt' => null])
        ->and(json($invited, 'link.purpose'))->toBe('invitation')
        ->and(json($invited, 'link.path'))->toBe("/admin/invite/{$secret}")
        ->and(body(accountLink($paths, $secret)))->toMatchArray(['purpose' => 'invitation', 'email' => 'grace@example.com', 'name' => ''])
        ->and(json(accountLink($paths, $secret, ['name' => ' ', 'password' => 'short']), 'errors'))->toBe(['name' => 'required', 'password' => 'too_short']);

    $accepted = accountLink($paths, $secret, ['name' => 'Grace Hopper', 'password' => NEW_PASSWORD]);

    expect($accepted->getStatusCode())->toBe(200)
        ->and(body($accepted))->toMatchArray(['type' => 'user', 'name' => 'Grace Hopper', 'role' => 'editor'])
        ->and(json(operation($paths, sessionCookie($accepted), 'me.get'), 'email'))->toBe('grace@example.com')
        ->and(accountLink($paths, $secret)->getStatusCode())->toBe(404)
        ->and(accountLink($paths, $secret, ['name' => 'Again', 'password' => NEW_PASSWORD])->getStatusCode())->toBe(404)
        ->and(json(operation($paths, $admin, 'users.list'), 'users.1'))->toMatchArray(['status' => 'active', 'name' => 'Grace Hopper', 'link' => null])
        ->and(json(operation($paths, $admin, 'users.list'), 'users.1.lastSignInAt'))->toBeString()
        ->and(json(operation($paths, $admin, 'operations.list', ['limit' => 1]), 'entries.0'))->toMatchArray(['operation' => 'auth.accept_invitation', 'outcome' => 'succeeded']);
});

it('refuses taken emails and unknown roles when inviting', function (): void {
    [$paths, $admin] = peopleFixture();

    expect(json(operation($paths, $admin, 'users.invite', ['email' => 'ADA@example.com', 'role' => 'editor']), 'errors'))->toBe(['email' => 'taken'])
        ->and(json(operation($paths, $admin, 'users.invite', ['email' => 'new@example.com', 'role' => '019a8b7c-0000-7000-8000-000000000000']), 'errors'))->toBe(['role' => 'unknown']);
});

it('lets invitations expire after seven days', function (): void {
    [$paths, $admin] = peopleFixture();
    [, $secret] = invite($paths, $admin);
    $connection = (new Container($paths))->connection();
    $expiresAt = jsonText(operation($paths, $admin, 'users.list'), 'users.1.link.expiresAt');

    expect(strtotime($expiresAt) - time())->toBeGreaterThan(6 * 86400)->toBeLessThanOrEqual(7 * 86400);

    $connection->execute('UPDATE ' . $connection->table('user_links') . " SET expires_at = '2000-01-01 00:00:00'");

    expect(accountLink($paths, $secret)->getStatusCode())->toBe(404)
        ->and(accountLink($paths, $secret, ['name' => 'Grace', 'password' => NEW_PASSWORD])->getStatusCode())->toBe(404)
        ->and(json(operation($paths, $admin, 'users.list'), 'users.1.link'))->toBeNull();
});

it('replaces an invitation link with a new one', function (): void {
    [$paths, $admin] = peopleFixture();
    [$id, $first] = invite($paths, $admin);

    $again = operation($paths, $admin, 'users.reinvite', ['id' => $id]);
    $second = jsonText($again, 'link.secret');

    expect($second)->not->toBe($first)
        ->and(accountLink($paths, $first)->getStatusCode())->toBe(404)
        ->and(accountLink($paths, $second)->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $admin, 'users.list'), 'users.1.link.purpose'))->toBe('invitation');

    accountLink($paths, $second, ['name' => 'Grace', 'password' => NEW_PASSWORD]);

    expect(json(operation($paths, $admin, 'users.reinvite', ['id' => $id]), 'reason'))->toBe('not_invited');
});

it('resets passwords with a one-day link that ends every session', function (): void {
    [$paths, $admin] = peopleFixture();
    $grace = createUser($paths, Role::Editor, 'grace@example.com');
    $old = signIn($paths, 'grace@example.com');

    $reset = operation($paths, $admin, 'users.createResetLink', ['id' => $grace->id]);
    $secret = jsonText($reset, 'link.secret');

    expect(json($reset, 'link.path'))->toBe("/admin/reset/{$secret}")
        ->and(strtotime(jsonText($reset, 'link.expiresAt')) - time())->toBeGreaterThan(23 * 3600)->toBeLessThanOrEqual(24 * 3600)
        ->and(body(accountLink($paths, $secret)))->toMatchArray(['purpose' => 'reset', 'email' => 'grace@example.com'])
        ->and(json(accountLink($paths, $secret, ['password' => 'short']), 'errors'))->toBe(['password' => 'too_short']);

    $done = accountLink($paths, $secret, ['password' => NEW_PASSWORD]);

    expect($done->getStatusCode())->toBe(200)
        ->and(operation($paths, $old, 'me.get')->getStatusCode())->toBe(401)
        ->and(operation($paths, sessionCookie($done), 'me.get')->getStatusCode())->toBe(200)
        ->and(accountLink($paths, $secret)->getStatusCode())->toBe(404)
        ->and(signInWith($paths, 'grace@example.com', TEST_PASSWORD)->getStatusCode())->toBe(401)
        ->and(signInWith($paths, 'grace@example.com', NEW_PASSWORD)->getStatusCode())->toBe(200);
});

it('issues reset links only to active people', function (): void {
    [$paths, $admin] = peopleFixture();
    [$id] = invite($paths, $admin);

    expect(json(operation($paths, $admin, 'users.createResetLink', ['id' => $id]), 'reason'))->toBe('invited');

    $grace = createUser($paths, Role::Editor, 'grace2@example.com');
    operation($paths, $admin, 'users.deactivate', ['id' => $grace->id]);

    expect(json(operation($paths, $admin, 'users.createResetLink', ['id' => $grace->id]), 'reason'))->toBe('deactivated')
        ->and(operation($paths, $admin, 'users.createResetLink', ['id' => '019a8b7c-0000-7000-8000-000000000000'])->getStatusCode())->toBe(404);
});

it('ends sessions and stops tokens of deactivated people, until they are reactivated', function (): void {
    [$paths, $admin] = peopleFixture();
    $grace = createUser($paths, Role::Developer, 'grace@example.com');
    $session = signIn($paths, 'grace@example.com');
    $token = jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Agent', 'role' => 'editor']), 'secret');
    [$invitedId, $link] = invite($paths, $admin, 'linus@example.com');

    $deactivated = operation($paths, $admin, 'users.deactivate', ['id' => $grace->id]);
    operation($paths, $admin, 'users.deactivate', ['id' => $invitedId]);

    expect(json($deactivated, 'user.status'))->toBe('deactivated')
        ->and(operation($paths, $session, 'me.get')->getStatusCode())->toBe(401)
        ->and(operation($paths, $token, 'me.get')->getStatusCode())->toBe(401)
        ->and(accountLink($paths, $link)->getStatusCode())->toBe(404)
        ->and(signInWith($paths, 'grace@example.com', TEST_PASSWORD)->getStatusCode())->toBe(401);

    expect(json(operation($paths, $admin, 'users.reactivate', ['id' => $grace->id]), 'user.status'))->toBe('active')
        ->and(json(operation($paths, $admin, 'users.reactivate', ['id' => $invitedId]), 'user.status'))->toBe('invited')
        ->and(operation($paths, $token, 'me.get')->getStatusCode())->toBe(200)
        ->and(operation($paths, signIn($paths, 'grace@example.com'), 'me.get')->getStatusCode())->toBe(200);
});

it('keeps an active admin and never lets admins deactivate themselves', function (): void {
    [$paths, $admin] = peopleFixture();
    $me = jsonText(operation($paths, $admin, 'me.get'), 'id');

    expect(json(operation($paths, $admin, 'users.deactivate', ['id' => $me]), 'reason'))->toBe('own_account')
        ->and(json(operation($paths, $admin, 'users.updateRole', ['id' => $me, 'role' => 'editor']), 'reason'))->toBe('last_admin');

    $grace = createUser($paths, Role::Admin, 'grace@example.com');
    $other = signIn($paths, 'grace@example.com');

    expect(json(operation($paths, $admin, 'users.updateRole', ['id' => $me, 'role' => 'developer']), 'user.role'))->toBe('developer')
        ->and(json(operation($paths, $other, 'users.updateRole', ['id' => $grace->id, 'role' => 'editor']), 'reason'))->toBe('last_admin')
        ->and(json(operation($paths, $other, 'users.deactivate', ['id' => $grace->id]), 'reason'))->toBe('own_account');
});

it('deletes people for good, keeping what they did under their ID without their name', function (): void {
    [$paths, $admin] = peopleFixture();
    $grace = createUser($paths, Role::Developer, 'grace@example.com');
    $session = signIn($paths, 'grace@example.com');
    operation($paths, $session, 'tokens.create', ['name' => 'Agent', 'role' => 'editor']);
    [$invitedId, $link] = invite($paths, $admin, 'linus@example.com');
    $container = testContainer($paths);
    $jobs = $container->jobs();
    $job = $jobs->create('test', 'grace', JobState::Converting, [], 1, $grace->id) ?? throw new LogicException('No job.');
    $container->connection()->execute(
        'UPDATE ' . $container->connection()->table('jobs') . ' SET data = :data WHERE id = :id',
        ['data' => json_encode(['actor' => ['type' => 'user', 'id' => $grace->id, 'name' => 'Test Developer']], JSON_THROW_ON_ERROR), 'id' => $job->id],
    );

    expect(json(operation($paths, $admin, 'users.delete', ['id' => $grace->id]), 'deleted'))->toBe($grace->id)
        ->and(json(operation($paths, $admin, 'users.delete', ['id' => $invitedId]), 'deleted'))->toBe($invitedId)
        ->and(operation($paths, $session, 'me.get')->getStatusCode())->toBe(401)
        ->and(signInWith($paths, 'grace@example.com', TEST_PASSWORD)->getStatusCode())->toBe(401)
        ->and(accountLink($paths, $link)->getStatusCode())->toBe(404)
        ->and(array_column((array) json(operation($paths, $admin, 'users.list'), 'users'), 'email'))->toBe(['ada@example.com'])
        ->and(operation($paths, $admin, 'users.reactivate', ['id' => $grace->id])->getStatusCode())->toBe(404)
        ->and(operation($paths, $admin, 'users.delete', ['id' => $grace->id])->getStatusCode())->toBe(404);

    // The newest entry of each operation.
    $entries = [];

    foreach ((array) json(operation($paths, $admin, 'operations.list'), 'entries') as $entry) {
        if (is_array($entry) && is_string($entry['operation'] ?? null)) {
            $entries[$entry['operation']] ??= $entry;
        }
    }

    expect($entries['tokens.create']['actor'] ?? null)->toBe(['type' => 'user', 'id' => $grace->id, 'name' => ''])
        ->and($entries['users.invite']['input'] ?? null)->toBe(['erased' => true])
        ->and($jobs->find($job->id)?->data['actor'] ?? null)->toBe(['type' => 'user', 'id' => $grace->id, 'name' => ''])
        ->and(json(operation($paths, $admin, 'users.invite', ['email' => 'grace@example.com', 'role' => 'editor']), 'user.email'))->toBe('grace@example.com');
});

it('erases a deleted person\'s profile changes from the log, also under the name earlier versions gave them', function (string $logged): void {
    [$paths, $admin] = peopleFixture();
    $grace = createUser($paths, Role::Developer, 'grace@example.com');
    $session = signIn($paths, 'grace@example.com');

    foreach (['before@example.com', 'grace@example.com'] as $email) {
        expect(operation($paths, $session, 'profile.update', ['name' => 'Grace', 'email' => $email, 'currentPassword' => TEST_PASSWORD])->getStatusCode())->toBe(200);
    }

    $connection = testContainer($paths)->connection();
    $log = $connection->table('operation_log');
    $connection->execute("UPDATE {$log} SET operation = :logged WHERE operation = 'profile.update'", ['logged' => $logged]);

    expect(operation($paths, $admin, 'users.delete', ['id' => $grace->id])->getStatusCode())->toBe(200)
        ->and($connection->fetchAll("SELECT input FROM {$log} WHERE operation = :logged AND input LIKE '%before@example.com%'", ['logged' => $logged]))->toBe([]);
})->with(['profile.update', 'account.profile.update']);

it('hands the tokens of a deleted person to someone active, or revokes them', function (): void {
    [$paths, $admin] = peopleFixture();
    $me = jsonText(operation($paths, $admin, 'me.get'), 'id');
    $grace = createUser($paths, Role::Developer, 'grace@example.com');
    $linus = createUser($paths, Role::Developer, 'linus@example.com');
    $graceToken = jsonText(operation($paths, signIn($paths, 'grace@example.com'), 'tokens.create', ['name' => 'Agent', 'role' => 'editor']), 'secret');
    $linusSession = signIn($paths, 'linus@example.com');
    $linusToken = jsonText(operation($paths, $linusSession, 'tokens.create', ['name' => 'Agent', 'role' => 'editor']), 'secret');
    operation($paths, $linusSession, 'contentTokens.create', ['name' => 'Other site']);
    operation($paths, signIn($paths, 'grace@example.com'), 'contentTokens.create', ['name' => 'Site']);

    expect(json(operation($paths, $admin, 'users.list'), 'users.1'))->toMatchArray(['id' => $grace->id, 'tokens' => 2, 'schedules' => 0]);

    operation($paths, $admin, 'users.delete', ['id' => $grace->id, 'transferTo' => $me]);
    operation($paths, $admin, 'users.delete', ['id' => $linus->id]);

    expect(operation($paths, $graceToken, 'me.get')->getStatusCode())->toBe(200)
        ->and(array_column((array) json(operation($paths, $admin, 'contentTokens.list'), 'tokens'), 'createdBy'))->toBe([$me])
        ->and(operation($paths, $linusToken, 'me.get')->getStatusCode())->toBe(401)
        ->and(json(operation($paths, $admin, 'users.list'), 'users.0'))->toMatchArray(['tokens' => 2]);
});

it('keeps an active admin and refuses deleting oneself or handing over to someone inactive', function (): void {
    [$paths, $admin] = peopleFixture();
    $me = jsonText(operation($paths, $admin, 'me.get'), 'id');
    $grace = createUser($paths, Role::Admin, 'grace@example.com');
    $other = signIn($paths, 'grace@example.com');
    [$invitedId] = invite($paths, $admin, 'linus@example.com');

    expect(json(operation($paths, $admin, 'users.delete', ['id' => $me]), 'reason'))->toBe('own_account')
        ->and(json(operation($paths, $admin, 'users.delete', ['id' => $grace->id, 'transferTo' => $invitedId]), 'errors'))->toBe(['transferTo' => 'inactive'])
        ->and(json(operation($paths, $admin, 'users.delete', ['id' => $grace->id, 'transferTo' => $grace->id]), 'errors'))->toBe(['transferTo' => 'inactive'])
        ->and(json(operation($paths, $admin, 'users.delete', ['id' => $grace->id, 'transferTo' => '019a8b7c-0000-7000-8000-000000000000']), 'errors'))->toBe(['transferTo' => 'unknown']);

    operation($paths, $other, 'users.deactivate', ['id' => $me]);

    expect(json(operation($paths, signIn($paths, 'grace@example.com'), 'users.delete', ['id' => $grace->id]), 'reason'))->toBe('own_account')
        ->and(operation($paths, $other, 'users.delete', ['id' => $me])->getStatusCode())->toBe(200);
});

it('applies role changes on the next request', function (): void {
    [$paths, $admin] = peopleFixture();
    $grace = createUser($paths, Role::Editor, 'grace@example.com');
    $session = signIn($paths, 'grace@example.com');

    expect(operation($paths, $session, 'tokens.list')->getStatusCode())->toBe(403);

    operation($paths, $admin, 'users.updateRole', ['id' => $grace->id, 'role' => 'developer']);

    expect(operation($paths, $session, 'tokens.list')->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $admin, 'users.updateRole', ['id' => $grace->id, 'role' => '019a8b7c-0000-7000-8000-000000000000']), 'errors'))->toBe(['role' => 'unknown']);
});

it('leaves people and roles to admins', function (string $name): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Developer);
    $session = signIn($paths);

    expect(json(operation($paths, $session, $name, ['id' => '019a8b7c-0000-7000-8000-000000000000']), 'reason'))->toBe('forbidden');
})->with(['users.list', 'users.invite', 'users.reinvite', 'users.createResetLink', 'users.updateRole', 'users.deactivate', 'users.reactivate', 'users.delete', 'roles.create', 'roles.update', 'roles.delete']);

it('signs in only active people, with the same answer for every failure', function (): void {
    [$paths, $admin] = peopleFixture();
    invite($paths, $admin);
    $connection = (new Container($paths))->connection();
    $connection->execute('UPDATE ' . $connection->table('users') . " SET password_hash = :hash WHERE email = 'grace@example.com'", ['hash' => (new PasswordHasher(TEST_PASSWORD_COST))->hash(TEST_PASSWORD)]);

    $invited = signInWith($paths, 'grace@example.com', TEST_PASSWORD);
    $wrong = signInWith($paths, 'ada@example.com', 'wrong password');

    expect($invited->getStatusCode())->toBe(401)
        ->and($invited->getContent())->toBe($wrong->getContent());
});

it('throttles sign-in attempts for an email from an address in the database', function (): void {
    [$paths] = peopleFixture();

    foreach (range(1, 5) as $attempt) {
        signInWith($paths, 'ada@example.com', 'wrong password');
    }

    $connection = (new Container($paths))->connection();

    // The refused attempt is counted too: each one is, before its password is checked.
    expect(signInWith($paths, 'ADA@example.com', TEST_PASSWORD)->getStatusCode())->toBe(429)
        ->and($connection->fetchValue('SELECT failures FROM ' . $connection->table('login_attempts')))->toBe(6);
});

it('lets people change their own name, email, and password', function (): void {
    [$paths, $admin] = peopleFixture();
    createUser($paths, Role::Editor, 'grace@example.com');
    $session = signIn($paths, 'grace@example.com');
    $other = signIn($paths, 'grace@example.com');

    $profile = operation($paths, $session, 'profile.update', ['name' => 'Grace Hopper', 'email' => 'Grace.Hopper@Example.com', 'currentPassword' => TEST_PASSWORD]);

    expect(json($profile, 'user'))->toMatchArray(['name' => 'Grace Hopper', 'email' => 'grace.hopper@example.com'])
        ->and(json(operation($paths, $session, 'profile.update', ['name' => 'Grace', 'email' => 'ADA@example.com', 'currentPassword' => TEST_PASSWORD]), 'errors'))->toBe(['email' => 'taken'])
        ->and(json(operation($paths, $session, 'password.update', ['currentPassword' => 'wrong', 'password' => NEW_PASSWORD]), 'errors'))->toBe(['currentPassword' => 'incorrect'])
        ->and(json(operation($paths, $session, 'password.update', ['currentPassword' => TEST_PASSWORD, 'password' => 'short']), 'errors'))->toBe(['password' => 'too_short'])
        ->and(operation($paths, $session, 'password.update', ['currentPassword' => TEST_PASSWORD, 'password' => NEW_PASSWORD])->getStatusCode())->toBe(200)
        ->and(operation($paths, $session, 'me.get')->getStatusCode())->toBe(200)
        ->and(operation($paths, $other, 'me.get')->getStatusCode())->toBe(401)
        ->and(json(operation($paths, $admin, 'operations.list', ['limit' => 1]), 'entries.0.input'))->toBe(['currentPassword' => '[redacted]', 'password' => '[redacted]'])
        ->and(signInWith($paths, 'grace.hopper@example.com', NEW_PASSWORD)->getStatusCode())->toBe(200);
});

it('keeps API tokens out of personal account changes', function (): void {
    [$paths, $admin] = peopleFixture();
    $token = jsonText(operation($paths, $admin, 'tokens.create', ['name' => 'Agent', 'role' => 'admin']), 'secret');

    expect(json(operation($paths, $token, 'profile.update', ['name' => 'Bot', 'email' => 'bot@example.com']), 'reason'))->toBe('users_only')
        ->and(json(operation($paths, $token, 'password.update', ['currentPassword' => 'x', 'password' => NEW_PASSWORD]), 'reason'))->toBe('users_only');
});

it('answers unknown, malformed, and cross-site link requests safely', function (): void {
    [$paths] = peopleFixture();
    $unknown = str_repeat('a', 43);

    expect(accountLink($paths, $unknown)->getStatusCode())->toBe(404)
        ->and(request('GET', '/api/auth/links/short', $paths->root)->getStatusCode())->toBe(404)
        ->and(request('POST', "/api/auth/links/{$unknown}", $paths->root, server: ['HTTP_ORIGIN' => 'https://evil.example'], json: '{}')->getStatusCode())->toBe(403);
});

it('adds accounts to an installation made before them, keeping its people active', function (): void {
    $paths = TemporaryInstallation::create();
    $connection = Connection::open(DatabaseConfig::sqlite(), $paths->root);
    $older = array_values(array_filter(Migrations::all(), static fn(Migration $migration): bool => ! $migration instanceof AddUserAccounts));
    (new Migrator($connection, $older))->migrate();
    $connection->execute(
        'INSERT INTO ' . $connection->table('users') . " (id, email, name, password_hash, role, created_at, updated_at)
        VALUES ('019a8b7c-0000-7000-8000-000000000001', 'ada@example.com', 'Ada', 'x', 'admin', '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
    );

    expect((new Migrator($connection))->migrate())->toBe(['2026_11_16_000011_add_user_accounts'])
        ->and($connection->fetchValue('SELECT status FROM ' . $connection->table('users')))->toBe('active')
        ->and($connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('roles')))->toBe(0);
});

it('uses a link once even when two requests race for it', function (): void {
    [$paths, $admin] = peopleFixture();
    [$id, $secret] = invite($paths, $admin);
    $links = (new Container($paths))->userLinks();

    expect($links->consume($secret))->toBeTrue()
        ->and($links->consume($secret))->toBeFalse()
        ->and(accountLink($paths, $secret, ['name' => 'Grace', 'password' => NEW_PASSWORD])->getStatusCode())->toBe(404)
        ->and(json(operation($paths, $admin, 'users.list'), 'users.1'))->toMatchArray(['id' => $id, 'status' => 'invited']);
});

it('leaves people and roles to people, never to API tokens', function (string $name): void {
    [$paths, $admin] = peopleFixture();
    $token = jsonText(operation($paths, $admin, 'tokens.create', ['name' => 'Agent', 'role' => 'admin']), 'secret');

    expect(json(operation($paths, $token, $name, ['id' => '019a8b7c-0000-7000-8000-000000000000', 'email' => 'x@example.com', 'role' => 'editor', 'name' => 'X', 'permissions' => []]), 'reason'))->toBe('users_only');
})->with(['users.list', 'users.invite', 'users.reinvite', 'users.createResetLink', 'users.updateRole', 'users.deactivate', 'users.reactivate', 'users.delete', 'roles.list', 'roles.create', 'roles.update', 'roles.delete']);

it('counts only guesses of the current password, and forgets them once it is right', function (): void {
    [$paths] = peopleFixture();
    createUser($paths, Role::Editor, 'grace@example.com');
    $session = signIn($paths, 'grace@example.com');
    $connection = (new Container($paths))->connection();
    $counted = static function () use ($connection): int {
        $failures = $connection->fetchValue('SELECT COALESCE(SUM(failures), 0) FROM ' . $connection->table('login_attempts'));

        return is_numeric($failures) ? (int) $failures : 0;
    };

    // The same email needs no password, so one sent with it is no guess.
    foreach (range(1, 6) as $attempt) {
        expect(operation($paths, $session, 'profile.update', ['name' => 'Grace ' . $attempt, 'email' => 'grace@example.com', 'currentPassword' => 'wrong guess'])->getStatusCode())->toBe(200);
    }

    expect($counted())->toBe(0);

    foreach (range(1, 4) as $attempt) {
        operation($paths, $session, 'password.update', ['currentPassword' => 'wrong guess', 'password' => NEW_PASSWORD]);
    }

    expect($counted())->toBe(4)
        ->and(operation($paths, $session, 'password.update', ['currentPassword' => TEST_PASSWORD, 'password' => NEW_PASSWORD])->getStatusCode())->toBe(200)
        ->and($counted())->toBe(0);

    // The right password with an email someone else has: refused, and no guess stays counted.
    foreach (range(1, 6) as $attempt) {
        expect(json(operation($paths, $session, 'profile.update', ['name' => 'Grace', 'email' => 'ada@example.com', 'currentPassword' => NEW_PASSWORD]), 'errors'))->toBe(['email' => 'taken']);
    }

    expect($counted())->toBe(0);
});

it('counts a guess of the current password before checking it, so guesses made at once share one limit', function (): void {
    [$paths] = peopleFixture();
    $grace = createUser($paths, Role::Editor, 'grace@example.com');
    $session = signIn($paths, 'grace@example.com');
    $throttle = (new Container($paths))->loginThrottle();

    // Five guesses that were counted and have not been answered yet.
    foreach (range(1, 5) as $guess) {
        expect($throttle->attempt(LoginThrottle::accountKey($grace->id)))->toBe(0);
    }

    expect(operation($paths, $session, 'password.update', ['currentPassword' => TEST_PASSWORD, 'password' => NEW_PASSWORD])->getStatusCode())->toBe(429);
});

it('throttles wrong current passwords like sign-ins, and a new password revokes pending links', function (): void {
    [$paths, $admin] = peopleFixture();
    $grace = createUser($paths, Role::Editor, 'grace@example.com');
    $session = signIn($paths, 'grace@example.com');
    $reset = jsonText(operation($paths, $admin, 'users.createResetLink', ['id' => $grace->id]), 'link.secret');

    foreach (range(1, 5) as $attempt) {
        expect(json(operation($paths, $session, 'password.update', ['currentPassword' => 'wrong guess', 'password' => NEW_PASSWORD]), 'errors'))
            ->toBe(['currentPassword' => 'incorrect']);
    }

    $throttled = operation($paths, $session, 'password.update', ['currentPassword' => TEST_PASSWORD, 'password' => NEW_PASSWORD]);

    expect($throttled->getStatusCode())->toBe(429)
        ->and(json($throttled, 'retryAfter'))->toBeGreaterThan(0)
        ->and(operation($paths, $session, 'profile.update', ['name' => 'Grace', 'email' => 'new@example.com', 'currentPassword' => TEST_PASSWORD])->getStatusCode())->toBe(429);

    $connection = (new Container($paths))->connection();
    $connection->execute('DELETE FROM ' . $connection->table('login_attempts'));

    expect(operation($paths, $session, 'password.update', ['currentPassword' => TEST_PASSWORD, 'password' => NEW_PASSWORD])->getStatusCode())->toBe(200)
        ->and(accountLink($paths, $reset)->getStatusCode())->toBe(404);
});

it('asks for the current password to change the email', function (): void {
    [$paths] = peopleFixture();
    createUser($paths, Role::Editor, 'grace@example.com');
    $session = signIn($paths, 'grace@example.com');
    $update = static fn(array $input): Response => operation($paths, $session, 'profile.update', array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));

    expect($update(['name' => 'Grace Hopper', 'email' => 'GRACE@example.com'])->getStatusCode())->toBe(200)
        ->and(json($update(['name' => 'Grace', 'email' => 'hopper@example.com']), 'errors'))->toBe(['currentPassword' => 'required'])
        ->and(json($update(['name' => 'Grace', 'email' => 'hopper@example.com', 'currentPassword' => 'wrong']), 'errors'))->toBe(['currentPassword' => 'incorrect'])
        ->and(json($update(['name' => 'Grace', 'email' => 'hopper@example.com', 'currentPassword' => TEST_PASSWORD]), 'user.email'))->toBe('hopper@example.com');
});

it('re-checks the last admin inside the transaction that demotes', function (): void {
    [$paths] = peopleFixture();
    $container = new Container($paths);
    $grace = createUser($paths, Role::Admin, 'grace@example.com');
    $ada = $container->users()->findByEmail('ada@example.com') ?? throw new LogicException('No admin.');
    $people = $container->userAdministration();

    expect(fn() => $container->connection()->transaction(static function () use ($people, $ada, $grace): void {
        $people->changeRole($ada->id, 'editor');
        $people->changeRole($grace->id, 'editor');
    }))->toThrow(Croon\Operations\OperationConflict::class)
        ->and($container->users()->countActive('admin'))->toBe(2);
});
