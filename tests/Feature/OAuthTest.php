<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Auth\ActorType;
use Croon\Auth\Authenticator;
use Croon\Auth\DestructiveCalls;
use Croon\Container;
use Croon\Http\Controller\OAuthRegisterController;
use Croon\OAuth\OAuthClients;
use Croon\OAuth\RedirectUri;
use Croon\Paths;
use Croon\Tests\Support\FakeClientDocuments;
use Croon\Tests\Support\FakeHostResolver;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\PasswordHasher;
use Croon\Users\Role;
use Croon\Webhooks\UrlGuard;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const OAUTH_REDIRECT = 'https://agent.example.com/callback';

/** A PKCE verifier and the challenge a client sends for it. */
const OAUTH_VERIFIER = 'a-verifier-of-at-least-forty-three-characters-0123';

function oauthChallenge(string $verifier = OAUTH_VERIFIER): string
{
    return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
}

/**
 * Posts a form, as OAuth clients do to the token endpoint.
 *
 * @param  array<string, string>  $fields
 */
function oauthForm(Paths $paths, string $uri, array $fields): Response
{
    return (new Application(testContainer($paths)))->handle(Request::create($uri, 'POST', $fields));
}

/**
 * Registers a client and returns its ID.
 *
 * @param  list<string>  $redirectUris
 */
function oauthClient(Paths $paths, array $redirectUris = [OAUTH_REDIRECT], string $name = 'Example Agent'): string
{
    $registered = request('POST', '/api/oauth/register', $paths->root, json: json_encode(['client_name' => $name, 'redirect_uris' => $redirectUris], JSON_THROW_ON_ERROR));

    return jsonText($registered, 'client_id');
}

/**
 * The authorization request a client sends a person's browser with.
 *
 * @param  array<string, string>  $changes
 * @return array<string, string>
 */
function oauthRequest(string $clientId, array $changes = []): array
{
    return $changes + [
        'clientId' => $clientId,
        'redirectUri' => OAUTH_REDIRECT,
        'responseType' => 'code',
        'codeChallenge' => oauthChallenge(),
        'codeChallengeMethod' => 'S256',
        'state' => 'xyz 123',
        'resource' => 'http://localhost/api/mcp',
    ];
}

/**
 * A person agrees to connect the client; returns the code the client is
 * sent back with.
 */
function oauthCode(Paths $paths, string $session, string $clientId, string $role = 'developer'): string
{
    $authorized = operation($paths, $session, 'connections.authorize', oauthRequest($clientId) + ['role' => $role]);
    parse_str((string) parse_url(jsonText($authorized, 'redirect'), PHP_URL_QUERY), $answer);

    return is_string($answer['code'] ?? null) ? $answer['code'] : throw new LogicException('No code: ' . $authorized->getContent());
}

/**
 * Exchanges a code for tokens.
 *
 * @param  array<string, string>  $changes
 */
function oauthTokens(Paths $paths, string $clientId, string $code, array $changes = []): Response
{
    return oauthForm($paths, '/api/oauth/token', $changes + [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'code' => $code,
        'redirect_uri' => OAUTH_REDIRECT,
        'code_verifier' => OAUTH_VERIFIER,
        'resource' => 'http://localhost/api/mcp',
    ]);
}

/**
 * Lists the tools as a client holding `$accessToken`.
 */
function oauthTools(Paths $paths, string $accessToken): Response
{
    return request('POST', '/api/mcp', $paths->root, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $accessToken], json: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
}

it('tells clients where and how agents sign in', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $unsigned = request('POST', '/api/mcp', $paths->root, json: '{"jsonrpc":"2.0","id":1,"method":"ping"}');
    $resource = request('GET', '/.well-known/oauth-protected-resource', $paths->root);
    $server = request('GET', '/.well-known/oauth-authorization-server', $paths->root);

    expect($unsigned->getStatusCode())->toBe(401)
        ->and($unsigned->headers->get('WWW-Authenticate'))->toBe('Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource"')
        ->and(body($resource))->toBe([
            'resource' => 'http://localhost/api/mcp',
            'authorization_servers' => ['http://localhost'],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Croon',
        ])
        ->and(body(request('GET', '/.well-known/oauth-protected-resource/api/mcp', $paths->root)))->toBe(body($resource))
        ->and(body($server))->toBe([
            'issuer' => 'http://localhost',
            'authorization_endpoint' => 'http://localhost/admin/authorize',
            'token_endpoint' => 'http://localhost/api/oauth/token',
            'registration_endpoint' => 'http://localhost/api/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ])
        // The address clients try last, which an installation in a subfolder can serve.
        ->and(body(request('GET', '/.well-known/openid-configuration', $paths->root)))->toBe(body($server))
        ->and(request('GET', '/.well-known/oauth-authorization-server', TemporaryInstallation::create()->root)->getStatusCode())->toBe(503);
});

it('connects an agent once a person signs in and agrees, with tokens for the MCP endpoint only', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $user = createUser($paths, Role::Admin);
    $session = signIn($paths);
    $clientId = oauthClient($paths);

    $prepared = operation($paths, $session, 'connections.prepare', oauthRequest($clientId));
    $authorized = operation($paths, $session, 'connections.authorize', oauthRequest($clientId) + ['role' => 'developer', 'destructive' => 'never']);
    [$address, $query] = explode('?', jsonText($authorized, 'redirect'), 2);
    parse_str($query, $answer);
    $tokens = oauthTokens($paths, $clientId, is_string($answer['code'] ?? null) ? $answer['code'] : '');
    $access = jsonText($tokens, 'access_token');

    expect($clientId)->toStartWith('crcl_')
        ->and(body($prepared))->toBe([
            'client' => ['name' => 'Example Agent'],
            'redirectHost' => 'agent.example.com',
            'loopback' => false,
            'refusal' => OAUTH_REDIRECT . '?error=access_denied&state=xyz%20123&iss=http%3A%2F%2Flocalhost',
        ])
        ->and($address)->toBe(OAUTH_REDIRECT)
        ->and($answer)->toMatchArray(['state' => 'xyz 123', 'iss' => 'http://localhost'])
        ->and($tokens->getStatusCode())->toBe(200)
        ->and($tokens->headers->get('Cache-Control'))->toContain('no-store')
        ->and(body($tokens))->toMatchArray(['token_type' => 'Bearer', 'expires_in' => 3600])
        ->and($access)->toStartWith('cra_')
        ->and(jsonText($tokens, 'refresh_token'))->toStartWith('crr_')
        ->and(oauthTools($paths, $access)->getStatusCode())->toBe(200)
        ->and(json(oauthTools($paths, $access), 'result.tools.0.name'))->toBeString()
        // The token is for the MCP endpoint: the admin API does not take it.
        ->and(operation($paths, $access, 'me.get')->getStatusCode())->toBe(401)
        ->and(request('POST', '/api/admin/me.get', $paths->root, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $access], json: '{}')->getStatusCode())->toBe(401);

    $listed = operation($paths, $session, 'connections.list');
    $who = request('POST', '/api/mcp', $paths->root, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $access], json: '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"me.get"}}');
    $id = jsonText($listed, 'connections.0.id');

    expect(json($listed, 'connections.0'))->toMatchArray(['client' => 'Example Agent', 'userId' => $user->id, 'userName' => 'Test Admin', 'role' => 'developer', 'destructive' => 'never', 'own' => true])
        // The agent acts as a token of that person, under the client's name.
        ->and(json($who, 'result.structuredContent'))->toMatchArray(['type' => 'token', 'id' => $id, 'name' => 'Example Agent', 'role' => 'developer'])
        ->and(testContainer($paths)->authenticator()->actor(ActorType::Token, $id)?->name)->toBe('Example Agent')
        ->and(operation($paths, $session, 'connections.revoke', ['id' => $id])->getStatusCode())->toBe(200)
        ->and(oauthTools($paths, $access)->getStatusCode())->toBe(401)
        ->and(json(operation($paths, $session, 'connections.list'), 'connections'))->toBe([]);
});

it('renews tokens by replacing them, and ends a connection whose refresh token comes back', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $clientId = oauthClient($paths);
    $other = oauthClient($paths, name: 'Other Agent');
    $first = oauthTokens($paths, $clientId, oauthCode($paths, signIn($paths), $clientId));
    $refresh = static fn(string $token, string $client): Response => oauthForm($paths, '/api/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $token]);

    $stolen = $refresh(jsonText($first, 'refresh_token'), $other);
    $second = $refresh(jsonText($first, 'refresh_token'), $clientId);

    expect([$stolen->getStatusCode(), json($stolen, 'error')])->toBe([400, 'invalid_grant'])
        ->and($second->getStatusCode())->toBe(200)
        ->and(jsonText($second, 'refresh_token'))->not->toBe(jsonText($first, 'refresh_token'))
        ->and(oauthTools($paths, jsonText($first, 'access_token'))->getStatusCode())->toBe(401)
        ->and(oauthTools($paths, jsonText($second, 'access_token'))->getStatusCode())->toBe(200);

    // The first refresh token again: someone else holds it, so the connection ends.
    $replayed = $refresh(jsonText($first, 'refresh_token'), $clientId);

    expect(json($replayed, 'error'))->toBe('invalid_grant')
        ->and(oauthTools($paths, jsonText($second, 'access_token'))->getStatusCode())->toBe(401)
        ->and(json($refresh(jsonText($second, 'refresh_token'), $clientId), 'error'))->toBe('invalid_grant');
});

it('ends a connection when any refresh token it replaced comes back, however long ago', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $clientId = oauthClient($paths);
    $refresh = static fn(Response $tokens): Response => oauthForm($paths, '/api/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => jsonText($tokens, 'refresh_token')]);
    $first = oauthTokens($paths, $clientId, oauthCode($paths, signIn($paths), $clientId));
    $latest = $refresh($refresh($refresh($first)));
    $database = testContainer($paths)->connection();
    $spent = static fn(): mixed => $database->fetchValue('SELECT COUNT(*) FROM ' . $database->table('spent_refresh_tokens'));

    expect($latest->getStatusCode())->toBe(200)
        ->and($spent())->toBe(3)
        ->and(oauthTools($paths, jsonText($latest, 'access_token'))->getStatusCode())->toBe(200)
        ->and(json($refresh($first), 'error'))->toBe('invalid_grant')
        ->and(oauthTools($paths, jsonText($latest, 'access_token'))->getStatusCode())->toBe(401)
        ->and(json($refresh($latest), 'error'))->toBe('invalid_grant')
        ->and($spent())->toBe(0);
});

it('gives a code once, to the client and address it was for, with the right verifier', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    $clientId = oauthClient($paths);
    $other = oauthClient($paths, name: 'Other Agent');
    $refused = static function (string $field, string $value) use ($paths, $session, $clientId): array {
        $response = oauthTokens($paths, $field === 'client_id' ? $value : $clientId, oauthCode($paths, $session, $clientId), [$field => $value]);

        return [$response->getStatusCode(), json($response, 'error')];
    };
    $code = oauthCode($paths, $session, $clientId);

    expect($refused('code_verifier', 'another-verifier-of-at-least-forty-three-characters'))->toBe([400, 'invalid_grant'])
        ->and($refused('redirect_uri', 'https://agent.example.com/other'))->toBe([400, 'invalid_grant'])
        ->and($refused('client_id', $other))->toBe([400, 'invalid_grant'])
        ->and($refused('client_id', 'crcl_unknown'))->toBe([401, 'invalid_client'])
        ->and($refused('resource', 'https://elsewhere.example.com/api/mcp'))->toBe([400, 'invalid_target'])
        ->and($refused('grant_type', 'password'))->toBe([400, 'unsupported_grant_type'])
        ->and(oauthTokens($paths, $clientId, $code)->getStatusCode())->toBe(200)
        ->and(json(oauthTokens($paths, $clientId, $code), 'error'))->toBe('invalid_grant')
        ->and(json(oauthTokens($paths, $clientId, 'crac_made-up'), 'error'))->toBe('invalid_grant');

    // A failed attempt spends the code too: the right verifier comes too late.
    $spent = oauthCode($paths, $session, $clientId);
    oauthTokens($paths, $clientId, $spent, ['code_verifier' => 'another-verifier-of-at-least-forty-three-characters']);

    expect(json(oauthTokens($paths, $clientId, $spent), 'error'))->toBe('invalid_grant');
});

it('lets codes, access tokens, and unused connections lapse', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $user = createUser($paths, Role::Admin);
    $container = testContainer($paths);
    $client = $container->oauthClients()->register('Example Agent', [OAUTH_REDIRECT], new DateTimeImmutable());
    $now = new DateTimeImmutable('2026-11-22 10:00:00', new DateTimeZone('UTC'));
    $codes = $container->authorizationCodes();
    $connections = $container->agentConnections();
    $issue = static fn(): string => $codes->issue($client, OAUTH_REDIRECT, oauthChallenge(), $user->id, 'developer', DestructiveCalls::Ask, $now);
    $issued = $connections->create($client, $user->id, 'developer', DestructiveCalls::Ask, $now);

    expect($codes->redeem($issue(), $client, OAUTH_REDIRECT, OAUTH_VERIFIER, $now->modify('+59 seconds')))->not->toBeNull()
        ->and($codes->redeem($issue(), $client, OAUTH_REDIRECT, OAUTH_VERIFIER, $now->modify('+60 seconds')))->toBeNull()
        ->and($connections->byAccessToken($issued['accessToken'], $now->modify('+59 minutes')))->not->toBeNull()
        ->and($connections->byAccessToken($issued['accessToken'], $now->modify('+60 minutes')))->toBeNull()
        ->and($connections->find($issued['connection']->id, $now->modify('+89 days')))->not->toBeNull()
        ->and($connections->find($issued['connection']->id, $now->modify('+90 days')))->toBeNull()
        ->and($connections->all($now->modify('+90 days')))->toBe([])
        ->and($connections->refresh($issued['refreshToken'], $client, $now->modify('+90 days')))->toBeNull()
        // Renewing in time gives it ninety days more.
        ->and($connections->refresh($issued['refreshToken'], $client, $now->modify('+89 days')))->not->toBeNull()
        ->and($connections->find($issued['connection']->id, $now->modify('+170 days')))->not->toBeNull();
});

it('keeps only so many clients nothing uses, and every one an agent or a code depends on', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $user = createUser($paths, Role::Admin);
    $container = testContainer($paths);
    $clients = $container->oauthClients();
    $now = new DateTimeImmutable('2026-11-22 10:00:00', new DateTimeZone('UTC'));
    $connected = $clients->register('Connected', [OAUTH_REDIRECT], $now);
    $waiting = $clients->register('Waiting', [OAUTH_REDIRECT], $now);
    $unused = $clients->register('Unused', [OAUTH_REDIRECT], $now);
    $container->agentConnections()->create($connected, $user->id, 'developer', DestructiveCalls::Ask, $now);
    $container->authorizationCodes()->issue($waiting, OAUTH_REDIRECT, oauthChallenge(), $user->id, 'developer', DestructiveCalls::Ask, $now);

    // Anyone may register: more than are kept, each newer than the three.
    for ($count = 1; $count <= OAuthClients::MAX_KEPT; $count++) {
        $clients->register('Flood ' . $count, [OAUTH_REDIRECT], $now->modify('+1 second'));
    }

    expect($clients->known($connected->clientId))->not->toBeNull()
        ->and($clients->known($waiting->clientId))->not->toBeNull()
        ->and($clients->known($unused->clientId))->toBeNull()
        ->and($container->connection()->fetchValue('SELECT COUNT(*) FROM croon_oauth_clients'))->toBe(OAuthClients::MAX_KEPT + 2);
});

it('answers the token endpoint from what it keeps, fetching nothing for whoever calls it', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $unknown = oauthForm($paths, '/api/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => 'https://agent.example.com/oauth/client.json', 'code' => 'crac_x']);

    expect([$unknown->getStatusCode(), json($unknown, 'error')])->toBe([401, 'invalid_client'])
        ->and(testContainer($paths)->connection()->fetchValue('SELECT COUNT(*) FROM croon_oauth_clients'))->toBe(0);
});

it('gives no new tokens once the person cannot act, and keeps a role an agent works with', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $admin = signIn($paths);
    $reviewers = jsonText(operation($paths, $admin, 'roles.create', ['name' => 'Reviewers', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    $reviewer = createUser($paths, $reviewers, 'reviewer@example.com');
    $clientId = oauthClient($paths);
    $tokens = oauthTokens($paths, $clientId, oauthCode($paths, signIn($paths, 'reviewer@example.com'), $clientId, $reviewers));
    $used = array_column(is_array(json(operation($paths, $admin, 'roles.list'), 'roles')) ? json(operation($paths, $admin, 'roles.list'), 'roles') : [], 'tokens', 'id');

    expect($tokens->getStatusCode())->toBe(200)
        // The agent counts as a token of its role, which cannot be deleted under it.
        ->and($used[$reviewers] ?? null)->toBe(1)
        ->and(json(operation($paths, $admin, 'roles.delete', ['id' => $reviewers]), 'reason'))->toBe('in_use');

    operation($paths, $admin, 'users.deactivate', ['id' => $reviewer->id]);
    $refreshed = oauthForm($paths, '/api/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $clientId, 'refresh_token' => jsonText($tokens, 'refresh_token')]);

    expect(json($refreshed, 'error'))->toBe('invalid_grant')
        // Nothing is left standing for a person who cannot act.
        ->and(json(operation($paths, $admin, 'connections.list'), 'connections'))->toBe([]);
});

it('refuses authorization requests that are not right, and sends nobody anywhere', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    createUser($paths, Role::Editor, 'editor@example.com');
    $session = signIn($paths);
    $editor = signIn($paths, 'editor@example.com');
    $clientId = oauthClient($paths, [OAUTH_REDIRECT, 'http://127.0.0.1:3000/callback']);
    $token = jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Agent', 'role' => 'admin']), 'secret');
    $errors = static fn(string $field, string $value): mixed => json(operation($paths, $session, 'connections.prepare', oauthRequest($clientId, [$field => $value])), 'errors');
    $loopback = operation($paths, $session, 'connections.prepare', oauthRequest($clientId, ['redirectUri' => 'http://127.0.0.1:51234/callback']));

    expect($errors('clientId', 'crcl_unknown'))->toBe(['clientId' => 'unknown'])
        ->and($errors('redirectUri', 'https://evil.example.com/callback'))->toBe(['redirectUri' => 'mismatch'])
        ->and($errors('resource', 'https://elsewhere.example.com/api/mcp'))->toBe(['resource' => 'mismatch'])
        ->and($errors('codeChallengeMethod', 'plain'))->toBe(['codeChallengeMethod' => 'invalid'])
        ->and($errors('codeChallenge', 'short'))->toBe(['codeChallenge' => 'invalid'])
        ->and($errors('responseType', 'token'))->toBe(['responseType' => 'invalid'])
        // An agent on the person's own machine listens on a port it picks each time.
        ->and(body($loopback))->toMatchArray(['redirectHost' => '127.0.0.1:51234', 'loopback' => true])
        // Nobody connects an agent with more than they have, or one that never asks.
        ->and(json(operation($paths, $editor, 'connections.authorize', oauthRequest($clientId) + ['role' => 'developer']), 'reason'))->toBe('role_too_high')
        ->and(operation($paths, $editor, 'connections.authorize', oauthRequest($clientId) + ['role' => 'editor'])->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $session, 'connections.authorize', oauthRequest($clientId) + ['role' => 'developer', 'destructive' => 'always']), 'errors'))->toBe(['destructive' => 'invalid'])
        ->and(json(operation($paths, $session, 'connections.authorize', oauthRequest($clientId) + ['role' => 'no-such-role']), 'errors'))->toHaveKey('role')
        // An agent cannot connect another.
        ->and(json(operation($paths, $token, 'connections.authorize', oauthRequest($clientId) + ['role' => 'developer']), 'reason'))->toBe('users_only')
        ->and(json(operation($paths, $token, 'connections.list'), 'reason'))->toBe('users_only');
});

it('shows people their own connections, and all of them to who manages tokens', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    createUser($paths, Role::Editor, 'editor@example.com');
    $admin = signIn($paths);
    $editor = signIn($paths, 'editor@example.com');
    $clientId = oauthClient($paths);
    $editorAccess = jsonText(oauthTokens($paths, $clientId, oauthCode($paths, $editor, $clientId, 'editor')), 'access_token');
    oauthTokens($paths, $clientId, oauthCode($paths, $admin, $clientId));
    $own = json(operation($paths, $editor, 'connections.list'), 'connections');
    $all = json(operation($paths, $admin, 'connections.list'), 'connections');
    $adminConnection = is_array($all) ? array_column($all, 'id', 'userName')['Test Admin'] ?? '' : '';

    expect($own)->toHaveCount(1)
        ->and($all)->toHaveCount(2)
        ->and(operation($paths, $editor, 'connections.revoke', ['id' => $adminConnection])->getStatusCode())->toBe(404)
        ->and(operation($paths, $admin, 'connections.revoke', ['id' => jsonText(operation($paths, $editor, 'connections.list'), 'connections.0.id')])->getStatusCode())->toBe(200)
        ->and(oauthTools($paths, $editorAccess)->getStatusCode())->toBe(401);
});

it('stops an agent when the person who connected it is deactivated, and narrows it with their role', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $developer = createUser($paths, Role::Developer, 'dev@example.com');
    $admin = signIn($paths);
    $clientId = oauthClient($paths);
    $access = jsonText(oauthTokens($paths, $clientId, oauthCode($paths, signIn($paths, 'dev@example.com'), $clientId)), 'access_token');
    $tools = static function () use ($paths, $access): array {
        $listed = json(oauthTools($paths, $access), 'result.tools');

        return array_column(is_array($listed) ? $listed : [], 'name');
    };

    expect($tools())->toContain('models.create');

    operation($paths, $admin, 'users.updateRole', ['id' => $developer->id, 'role' => 'editor']);

    expect($tools())->toContain('records.create')
        ->and(in_array('models.create', $tools(), true))->toBeFalse();

    operation($paths, $admin, 'users.deactivate', ['id' => $developer->id]);

    expect(oauthTools($paths, $access)->getStatusCode())->toBe(401);
});

it('stops the agents of a person whose password is chosen again, by a reset link or by recovery', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $developer = createUser($paths, Role::Developer, 'dev@example.com');
    $clientId = oauthClient($paths);
    $connect = static fn(?string $email = null): string => jsonText(oauthTokens($paths, $clientId, oauthCode($paths, $email === null ? signIn($paths) : signIn($paths, $email), $clientId)), 'access_token');
    $ofDeveloper = $connect('dev@example.com');
    $ofAdmin = $connect();

    $secret = jsonText(operation($paths, signIn($paths), 'users.createResetLink', ['id' => $developer->id]), 'link.secret');
    request('POST', "/api/auth/links/{$secret}", $paths->root, json: json_encode(['password' => 'a new long password'], JSON_THROW_ON_ERROR));

    expect(oauthTools($paths, $ofDeveloper)->getStatusCode())->toBe(401)
        ->and(oauthTools($paths, $ofAdmin)->getStatusCode())->toBe(200);

    testTeam(false);
    file_put_contents($paths->storage('recover'), "RCVR-1234-5678-9012\n");
    request('POST', '/api/auth/recover', $paths->root, json: json_encode(['code' => 'RCVR-1234-5678-9012', 'password' => 'another long password'], JSON_THROW_ON_ERROR));

    expect(oauthTools($paths, $ofAdmin)->getStatusCode())->toBe(401);
});

it('registers only so many clients from one address in an hour', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $register = static fn(string $address): Response => request('POST', '/api/oauth/register', $paths->root, json: json_encode(['client_name' => 'Example Agent', 'redirect_uris' => [OAUTH_REDIRECT]], JSON_THROW_ON_ERROR), server: ['REMOTE_ADDR' => $address]);

    foreach (range(1, OAuthRegisterController::MAXIMUM_REGISTRATIONS) as $registration) {
        expect($register('2001:db8:1:2::' . $registration)->getStatusCode())->toBe(201);
    }

    $refused = $register('2001:db8:1:2::ffff');

    expect($refused->getStatusCode())->toBe(429)
        ->and(json($refused, 'error'))->toBe('too_many_requests')
        ->and((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and($register('2001:db8:1:3::1')->getStatusCode())->toBe(201);
});

it('registers only clients it can send back safely', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $register = static fn(mixed $metadata): Response => request('POST', '/api/oauth/register', $paths->root, json: is_string($metadata) ? $metadata : json_encode($metadata, JSON_THROW_ON_ERROR));
    $registered = $register(['client_name' => 'Local Agent', 'redirect_uris' => ['http://localhost:8123/cb', OAUTH_REDIRECT], 'token_endpoint_auth_method' => 'none']);

    expect($registered->getStatusCode())->toBe(201)
        ->and(body($registered))->toMatchArray([
            'client_name' => 'Local Agent',
            'redirect_uris' => ['http://localhost:8123/cb', OAUTH_REDIRECT],
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
        ])
        ->and(json($register(['client_name' => 'Plain', 'redirect_uris' => ['http://agent.example.com/cb']]), 'error'))->toBe('invalid_redirect_uri')
        ->and(json($register(['client_name' => 'Fragment', 'redirect_uris' => ['https://agent.example.com/cb#x']]), 'error'))->toBe('invalid_redirect_uri')
        ->and(json($register(['client_name' => 'None', 'redirect_uris' => []]), 'error'))->toBe('invalid_redirect_uri')
        ->and(json($register(['client_name' => " \n", 'redirect_uris' => [OAUTH_REDIRECT]]), 'error'))->toBe('invalid_client_metadata')
        // A name must read as it is written: no characters that reorder or hide text.
        ->and(json($register(['client_name' => "Claude\u{202E}edualC", 'redirect_uris' => [OAUTH_REDIRECT]]), 'error'))->toBe('invalid_client_metadata')
        ->and(json($register('{not json'), 'error'))->toBe('invalid_client_metadata')
        ->and($register('{not json')->getStatusCode())->toBe(400);
});

it('knows a client by its metadata document, read once in a while and never from a private network', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $url = 'https://agent.example.com/oauth/client.json';
    $document = static fn(array $changes = []): string => json_encode($changes + ['client_id' => $url, 'client_name' => 'Hosted Agent', 'redirect_uris' => [OAUTH_REDIRECT]], JSON_THROW_ON_ERROR);
    $documents = new FakeClientDocuments([
        $url => $document(),
        'https://agent.example.com/other.json' => $document(),
        'https://agent.example.com/bad.json' => $document(['client_id' => 'https://agent.example.com/bad.json', 'redirect_uris' => ['http://agent.example.com/cb']]),
        'https://intranet.example.com/client.json' => $document(['client_id' => 'https://intranet.example.com/client.json']),
    ]);
    $clients = new OAuthClients(
        testContainer($paths)->connection(),
        new UrlGuard(new FakeHostResolver(['agent.example.com' => ['93.184.216.34'], 'intranet.example.com' => ['10.0.0.5']])),
        $documents,
    );
    $now = new DateTimeImmutable('2026-11-22 10:00:00', new DateTimeZone('UTC'));

    expect($clients->find($url, $now))->toMatchObject(['clientId' => $url, 'name' => 'Hosted Agent', 'redirectUris' => [OAUTH_REDIRECT]])
        ->and($clients->find($url, $now->modify('+59 minutes')))->not->toBeNull()
        ->and($documents->fetches)->toBe(1)
        ->and($clients->find($url, $now->modify('+61 minutes')))->not->toBeNull()
        ->and($documents->fetches)->toBe(2)
        // A document must name its own address as its ID, and hold addresses fit to send people to.
        ->and($clients->find('https://agent.example.com/other.json', $now))->toBeNull()
        ->and($clients->find('https://agent.example.com/bad.json', $now))->toBeNull()
        ->and($clients->find('https://agent.example.com/missing.json', $now))->toBeNull()
        ->and($clients->find('https://intranet.example.com/client.json', $now))->toBeNull()
        ->and($clients->find('http://agent.example.com/oauth/client.json', $now))->toBeNull()
        ->and($clients->find('https://agent.example.com', $now))->toBeNull();
});

it('asks a person to connect a client known by its metadata document, read before the transaction', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    $url = 'https://agent.example.com/oauth/client.json';
    $outside = [];
    $container = null;
    $container = new Container(
        $paths,
        hostResolver: new FakeHostResolver(['agent.example.com' => ['93.184.216.34']]),
        passwords: new PasswordHasher(TEST_PASSWORD_COST),
        packages: testContainerPackages(),
        clientDocuments: new FakeClientDocuments(
            [$url => json_encode(['client_id' => $url, 'client_name' => 'Hosted Agent', 'redirect_uris' => [OAUTH_REDIRECT]], JSON_THROW_ON_ERROR)],
            static function () use (&$container, &$outside): void {
                // What waits for a commit runs at once only outside a transaction.
                $ran = false;
                $container?->connection()->afterCommit(static function () use (&$ran): void {
                    $ran = true;
                });
                $outside[] = $ran;
            },
        ),
    );
    $ask = static function (string $operation, array $input) use ($container, $session): Response {
        $request = Request::create('/api/admin/' . $operation, 'POST', cookies: [Authenticator::SESSION_COOKIE => $session], content: json_encode($input, JSON_THROW_ON_ERROR));
        $request->headers->set('Content-Type', 'application/json');

        return (new Application($container))->handle($request);
    };
    $response = $ask('connections.prepare', oauthRequest($url));
    $missing = 'https://agent.example.com/oauth/missing.json';

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'client.name'))->toBe('Hosted Agent')
        ->and($container->oauthClients()->known($url)?->redirectUris)->toBe([OAUTH_REDIRECT])
        // The client it kept is the one the person then agrees to connect.
        ->and($ask('connections.authorize', oauthRequest($url) + ['role' => 'developer'])->getStatusCode())->toBe(200)
        ->and(json($ask('connections.prepare', oauthRequest($missing)), 'errors'))->toBe(['clientId' => 'unknown'])
        // No transaction stays open while a document is read over the network.
        ->and($outside)->toBe([true, true]);
});

it('matches a registered address exactly, but for the port of this machine', function (): void {
    expect(RedirectUri::matches('https://a.example.com/cb', ['https://a.example.com/cb']))->toBeTrue()
        ->and(RedirectUri::matches('https://a.example.com/cb/', ['https://a.example.com/cb']))->toBeFalse()
        ->and(RedirectUri::matches('https://a.example.com:8443/cb', ['https://a.example.com/cb']))->toBeFalse()
        ->and(RedirectUri::matches('http://127.0.0.1:9000/cb', ['http://127.0.0.1:3000/cb']))->toBeTrue()
        ->and(RedirectUri::matches('http://localhost:9000/cb', ['http://localhost/cb']))->toBeTrue()
        ->and(RedirectUri::matches('http://127.0.0.1:9000/other', ['http://127.0.0.1:3000/cb']))->toBeFalse()
        ->and(RedirectUri::matches('http://localhost:9000/cb', ['http://127.0.0.1:3000/cb']))->toBeFalse()
        ->and(RedirectUri::matches('http://[::1]:9000/cb', ['http://[::1]:3000/cb']))->toBeTrue()
        ->and(RedirectUri::valid('https://a.example.com/cb?x=1'))->toBeTrue()
        ->and(RedirectUri::valid('https://user@a.example.com/cb'))->toBeFalse()
        ->and(RedirectUri::valid('javascript:alert(1)'))->toBeFalse()
        ->and(RedirectUri::valid('http://[::1]:7000/cb'))->toBeTrue();
});

it('stops the agents a suspended person connected, and keeps their API tokens working', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    createUser($paths, Role::Developer, 'grace@example.com');
    $developer = signIn($paths, 'grace@example.com');
    $token = jsonText(operation($paths, $developer, 'tokens.create', ['name' => 'Build', 'role' => 'developer']), 'secret');
    $clientId = oauthClient($paths);
    $tokens = oauthTokens($paths, $clientId, oauthCode($paths, $developer, $clientId));
    testTeam(false);

    expect(oauthTools($paths, jsonText($tokens, 'access_token'))->getStatusCode())->toBe(401)
        ->and(json(operation($paths, $token, 'me.get'), 'role'))->toBe('developer')
        ->and(operation($paths, $token, 'schema.get')->getStatusCode())->toBe(200);

    testTeam(true);

    expect(oauthTools($paths, jsonText($tokens, 'access_token'))->getStatusCode())->toBe(200);
});

it('connects agents only as the admin without a team', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $admin = signIn($paths);
    $clientId = oauthClient($paths);
    testTeam(false);

    expect(json(operation($paths, $admin, 'connections.authorize', oauthRequest($clientId) + ['role' => 'developer']), 'errors'))->toBe(['role' => 'pro_required'])
        ->and(oauthCode($paths, $admin, $clientId, 'admin'))->toBeString();
});
