<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Auth\Authenticator;
use Croon\Paths;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asks for the OpenAPI document with a session cookie, an API token, or
 * nothing.
 *
 * @param  array<string, string>  $server
 */
function openApi(Paths $paths, ?string $session = null, array $server = []): Response
{
    return request(
        'GET',
        '/api/admin/openapi.json',
        $paths->root,
        server: $server,
        cookies: $session === null ? [] : [Authenticator::SESSION_COOKIE => $session],
    );
}

/**
 * How the document describes the operation `$name`.
 *
 * @return array<mixed>
 */
function openApiOperation(Response $response, string $name): array
{
    $paths = body($response)['paths'] ?? null;
    $item = is_array($paths) ? $paths['/api/admin/' . $name] ?? null : null;

    return is_array($item) && is_array($item['post'] ?? null) ? $item['post'] : [];
}

it('serves the admin API as an OpenAPI document to people and tokens', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    createUser($paths, Role::Editor, 'editor@example.com');
    $admin = signIn($paths);
    $secret = jsonText(operation($paths, $admin, 'tokens.create', ['name' => 'Agent', 'role' => 'developer']), 'secret');
    $response = openApi($paths, $admin);
    $operations = testContainer($paths)->catalog('http://localhost')->all();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Type'))->toBe('application/json')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and(json($response, 'openapi'))->toBe('3.1.0')
        ->and(json($response, 'info.version'))->toBe(Application::VERSION)
        ->and(json($response, 'servers'))->toBe([['url' => 'http://localhost']])
        ->and(json($response, 'paths'))->toHaveCount(count($operations))
        ->and(openApiOperation($response, 'tokens.create'))->toBe([
            'operationId' => 'tokens.create',
            'tags' => ['tokens'],
            'description' => 'Creates an API token for an agent or an integration and returns its secret, shown only this once.',
            'x-permission' => 'tokens.manage',
            'x-changes-data' => true,
            'x-people-only' => true,
            'requestBody' => [
                'required' => true,
                'content' => ['application/json' => ['schema' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'description' => 'Name that tells the token apart in the panel and the operation log.', 'maxLength' => 100],
                        'role' => ['type' => 'string', 'description' => 'ID of the role the token acts with, built-in (`admin`, `developer`, `editor`) or custom; never more access than your own role. Without Croon Pro, only `admin` (`pro_required`).'],
                        'readOnly' => ['type' => 'boolean', 'description' => 'True for a token that may only run operations that change no data. False by default.'],
                        'destructive' => ['type' => 'string', 'enum' => ['never', 'ask', 'always'], 'description' => 'What it does with destructive operations outside development: `ask` (the default) runs one once the person the agent works for confirmed it, `never` refuses them, `always` runs them at once, for automation such as a deployment.'],
                    ],
                    'required' => ['name', 'role'],
                ]]],
            ],
            'responses' => [
                '200' => ['description' => 'The result of the operation.', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                'default' => ['$ref' => '#/components/responses/Problem'],
            ],
        ])
        // An operation without input still takes an object, never a list.
        ->and((string) $response->getContent())->toContain('"properties": {}')
        ->and(openApiOperation($response, 'me.get')['requestBody'] ?? null)->toMatchArray(['required' => false])
        // Operations tokens and agents may run say they are not for people only.
        ->and(openApiOperation($response, 'records.list')['x-people-only'] ?? null)->toBeFalse()
        // Everyone gets the whole API, whatever they may run.
        ->and(json(openApi($paths, signIn($paths, 'editor@example.com')), 'paths'))->toHaveCount(count($operations))
        ->and(json(openApi($paths, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret]), 'paths'))->toHaveCount(count($operations));
});

it('names every operation once, each under the tag of its area', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $response = openApi($paths, signIn($paths));
    $documentPaths = json($response, 'paths');
    $names = array_map(
        static fn(int|string $path): string => substr((string) $path, strlen('/api/admin/')),
        array_keys(is_array($documentPaths) ? $documentPaths : []),
    );
    $sorted = $names;
    sort($sorted);

    expect($names)->toBe($sorted)->toContain('models.create', 'records.update', 'operations.describe');

    foreach ($names as $name) {
        expect(openApiOperation($response, $name))->toMatchArray(['operationId' => $name, 'tags' => [explode('.', $name)[0]]]);
    }
});

it('refuses the document to anyone not signed in, and to other sites', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);

    expect(openApi($paths)->getStatusCode())->toBe(401)
        ->and(openApi($paths, server: ['HTTP_AUTHORIZATION' => 'Bearer cr_unknown'])->getStatusCode())->toBe(401)
        ->and(openApi($paths, $session, ['HTTP_SEC_FETCH_SITE' => 'cross-site'])->getStatusCode())->toBe(403)
        ->and(openApi($paths, $session, ['HTTP_SEC_FETCH_SITE' => 'same-origin'])->getStatusCode())->toBe(200)
        ->and(openApi(TemporaryInstallation::create())->getStatusCode())->toBe(503)
        // Only reading it is a route of its own: a POST is an unknown operation.
        ->and(operation($paths, $session, 'openapi.json')->getStatusCode())->toBe(404)
        ->and(request('HEAD', '/api/admin/openapi.json', $paths->root, cookies: [Authenticator::SESSION_COOKIE => $session])->getStatusCode())->toBe(200);
});
