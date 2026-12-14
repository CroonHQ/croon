<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Auth\Authenticator;
use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\Environment;
use Croon\Container;
use Croon\Operations\Operation;
use Croon\Paths;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Tests\Support\WebhookHarness;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An installation with an admin, and an API token of `$role`.
 *
 * @return array{Paths, string} the installation and the token's secret
 */
function mcpInstallation(string $role = 'developer', bool $readOnly = false): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $token = operation($paths, signIn($paths), 'tokens.create', ['name' => 'Agent', 'role' => $role, 'readOnly' => $readOnly]);

    return [$paths, jsonText($token, 'secret')];
}

/**
 * Sends one message to the MCP endpoint with an API token.
 *
 * @param  array<string, mixed>|string  $message  a JSON-RPC message, or a raw body
 * @param  array<string, string>  $server  `HTTP_*` keys set request headers
 */
function mcp(Paths $paths, ?string $secret, array|string $message, array $server = []): Response
{
    return request(
        'POST',
        '/api/mcp',
        $paths->root,
        server: $server + ($secret === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret]),
        json: is_string($message) ? $message : json_encode($message, JSON_THROW_ON_ERROR),
    );
}

/**
 * Calls a method as the clients of the revisions with a handshake do.
 *
 * @param  array<string, mixed>  $params
 */
function mcpLegacy(Paths $paths, string $secret, string $method, array $params = []): Response
{
    return mcp(
        $paths,
        $secret,
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params],
        ['HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25'],
    );
}

/**
 * Calls a method as the clients of the revision without a handshake do,
 * with its version and capabilities in the body and its headers.
 *
 * @param  array<string, mixed>  $params
 * @param  array<string, string>  $server  headers that replace the right ones
 */
function mcpModern(Paths $paths, string $secret, string $method, array $params = [], array $server = [], string $version = '2026-07-28'): Response
{
    $meta = [
        'io.modelcontextprotocol/protocolVersion' => $version,
        'io.modelcontextprotocol/clientInfo' => ['name' => 'Test client', 'version' => '1.0.0'],
        'io.modelcontextprotocol/clientCapabilities' => (object) [],
    ];
    $name = is_string($params['name'] ?? null) ? ['HTTP_MCP_NAME' => $params['name']] : [];

    return mcp(
        $paths,
        $secret,
        ['jsonrpc' => '2.0', 'id' => 'call-1', 'method' => $method, 'params' => $params + ['_meta' => $meta]],
        $server + ['HTTP_MCP_PROTOCOL_VERSION' => $version, 'HTTP_MCP_METHOD' => $method] + $name,
    );
}

/**
 * Names of the tools a token is offered.
 *
 * @return list<string>
 */
function mcpTools(Paths $paths, string $secret): array
{
    $tools = json(mcpLegacy($paths, $secret, 'tools/list'), 'result.tools');

    return is_array($tools) ? array_values(array_filter(array_column($tools, 'name'), is_string(...))) : [];
}

it('accepts API tokens only, and no request from another site', function (): void {
    [$paths, $secret] = mcpInstallation();
    $ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
    $unsigned = mcp($paths, null, $ping);
    $session = request('POST', '/api/mcp', $paths->root, json: json_encode($ping, JSON_THROW_ON_ERROR), cookies: [Authenticator::SESSION_COOKIE => signIn($paths)]);

    expect($unsigned->getStatusCode())->toBe(401)
        ->and($unsigned->headers->get('WWW-Authenticate'))->toStartWith('Bearer resource_metadata=')
        ->and(mcp($paths, 'cr_unknown', $ping)->getStatusCode())->toBe(401)
        ->and($session->getStatusCode())->toBe(401)
        ->and(mcp($paths, $secret, $ping, ['HTTP_ORIGIN' => 'https://evil.example'])->getStatusCode())->toBe(403)
        ->and(mcp($paths, $secret, $ping, ['HTTP_ORIGIN' => 'http://localhost'])->getStatusCode())->toBe(200)
        ->and(mcp($paths, $secret, $ping)->getStatusCode())->toBe(200)
        ->and(mcp($paths, $secret, $ping)->headers->get('Cache-Control'))->toContain('no-store')
        // No stream to open and no session to end.
        ->and(request('GET', '/api/mcp', $paths->root, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret])->getStatusCode())->toBe(405)
        ->and(request('DELETE', '/api/mcp', $paths->root, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret])->getStatusCode())->toBe(405)
        ->and(mcp(TemporaryInstallation::create(), $secret, $ping)->getStatusCode())->toBe(503);
});

it('answers the handshake of earlier revisions without keeping a session', function (): void {
    [$paths, $secret] = mcpInstallation();
    $initialize = static fn(string $version): Response => mcp($paths, $secret, [
        'jsonrpc' => '2.0',
        'id' => 0,
        'method' => 'initialize',
        'params' => ['protocolVersion' => $version, 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Test client', 'version' => '1.0.0']],
    ]);
    $response = $initialize('2025-06-18');
    $initialized = mcp($paths, $secret, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->has('Mcp-Session-Id'))->toBeFalse()
        ->and(json($response, 'id'))->toBe(0)
        ->and(json($response, 'result.protocolVersion'))->toBe('2025-06-18')
        ->and(json($response, 'result.serverInfo'))->toBe(['name' => 'croon', 'title' => 'Croon', 'version' => Application::VERSION])
        ->and((string) $response->getContent())->toContain('"capabilities":{"tools":{}}')
        ->and(jsonText($response, 'result.instructions'))->toContain('schema.get')
        // A version it does not speak is answered with the newest it does.
        ->and(json($initialize('2024-11-05'), 'result.protocolVersion'))->toBe('2025-11-25')
        ->and(json($initialize('2026-07-28'), 'result.protocolVersion'))->toBe('2025-11-25')
        ->and($initialized->getStatusCode())->toBe(202)
        ->and($initialized->getContent())->toBe('')
        ->and((string) mcpLegacy($paths, $secret, 'ping')->getContent())->toBe('{"jsonrpc":"2.0","id":1,"result":{}}')
        // Clients older than the version header send none.
        ->and(json(mcp($paths, $secret, ['jsonrpc' => '2.0', 'id' => 'a', 'method' => 'ping']), 'id'))->toBe('a')
        ->and(json(mcpLegacy($paths, $secret, 'resources/list'), 'error.code'))->toBe(-32601)
        ->and(mcpLegacy($paths, $secret, 'resources/list')->getStatusCode())->toBe(200);
});

it('tells agents how to behave where it runs: samples in development, drafts where content is real', function (): void {
    [$paths, $secret] = mcpInstallation();
    $instructions = static fn(): string => jsonText(mcpLegacy($paths, $secret, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'Test client', 'version' => '1.0.0']]), 'result.instructions');
    $development = $instructions();
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, Environment::Production, $config->schemaEditing, $config->secret, $config->database));
    $production = $instructions();

    expect($development)->toContain('in development', '`sample: true`')
        ->and($development)->not->toContain('as a draft')
        ->and($production)->toContain('in production', 'Leave what you write as a draft', 'one at a time')
        ->and($production)->not->toContain('`sample: true`');
});

it('offers each operation the token may run as a tool', function (): void {
    [$paths, $developer] = mcpInstallation();
    $admin = signIn($paths);
    $secretOf = static fn(string $role, bool $readOnly): string => jsonText(
        operation($paths, $admin, 'tokens.create', ['name' => 'Other', 'role' => $role, 'readOnly' => $readOnly]),
        'secret',
    );
    $catalog = testContainer($paths)->catalog('http://localhost');
    $runnable = array_map(
        static fn(Operation $operation): string => $operation->name(),
        $catalog->runnableBy(testContainer($paths)->authenticator()->authenticate(
            Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $developer]),
        ) ?? throw new LogicException('No actor.')),
    );
    $tools = mcpTools($paths, $developer);
    $described = $catalog->get('models.create')->describe();
    $forEditor = mcpTools($paths, $secretOf('editor', false));
    $forReader = mcpTools($paths, $secretOf('developer', true));
    $response = mcpLegacy($paths, $developer, 'tools/list');

    expect($tools)->toBe($runnable)
        ->toContain('models.create', 'records.create', 'operations.describe')
        ->and(array_intersect(['users.invite', 'project.update'], $tools))->toBe([])
        // What only people run is no tool, whatever the token's role.
        ->and(array_intersect(['tokens.create', 'password.update', 'connections.authorize'], $tools))->toBe([])
        ->and($forEditor)->toContain('records.create')
        ->and(array_intersect(['models.create', 'tokens.list'], $forEditor))->toBe([])
        ->and($forReader)->toContain('schema.get', 'records.list')
        ->and(array_intersect(['models.create', 'records.create'], $forReader))->toBe([])
        // A tool is its operation: name, summary, input, and whether it only reads.
        ->and(json($response, 'result.tools.' . array_search('models.create', $tools, true)))->toBe([
            'name' => 'models.create',
            'description' => $described->summary,
            'inputSchema' => json_decode(json_encode($described->input->toArray(), JSON_THROW_ON_ERROR), true),
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false],
        ])
        ->and(json($response, 'result.tools.' . array_search('schema.get', $tools, true) . '.annotations'))->toBe(['readOnlyHint' => true])
        ->and(json($response, 'result.resultType'))->toBeNull();
});

it('runs the operation of a tool through the engine, as its token', function (): void {
    [$paths, $secret] = mcpInstallation();
    $response = mcpLegacy($paths, $secret, 'tools/call', [
        'name' => 'models.create',
        'arguments' => ['apiKey' => 'article', 'kind' => 'collection', 'label' => 'Article'],
    ]);
    $text = json_decode(jsonText($response, 'result.content.0.text'), true);
    $entries = body(operation($paths, signIn($paths), 'operations.list'))['entries'] ?? [];
    $logged = array_column(is_array($entries) ? $entries : [], 'outcome', 'operation');

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'result.isError'))->toBeFalse()
        ->and(json($response, 'result.content.0.type'))->toBe('text')
        ->and(json($response, 'result.structuredContent.model.apiKey'))->toBe('article')
        ->and($text)->toBe(json($response, 'result.structuredContent'))
        ->and(json(mcpLegacy($paths, $secret, 'tools/call', ['name' => 'schema.get']), 'result.structuredContent.models.0.apiKey'))->toBe('article')
        ->and($logged['models.create'] ?? null)->toBe('succeeded')
        // An operation with an empty result still answers an object.
        ->and((string) mcpLegacy($paths, $secret, 'tools/call', ['name' => 'me.get', 'arguments' => (object) []])->getContent())->toContain('"structuredContent":{');
});

it('tells the agent why the engine refused, as a result it can read', function (): void {
    [$paths, $secret] = mcpInstallation(readOnly: true);
    $denied = mcpLegacy($paths, $secret, 'tools/call', ['name' => 'models.create', 'arguments' => ['apiKey' => 'article', 'kind' => 'collection', 'label' => 'Article']]);
    [$paths, $editor] = mcpInstallation('editor');
    $forbidden = mcpLegacy($paths, $editor, 'tools/call', ['name' => 'models.create', 'arguments' => ['apiKey' => 'article', 'kind' => 'collection', 'label' => 'Article']]);
    [$paths, $secret] = mcpInstallation();
    $invalid = mcpLegacy($paths, $secret, 'tools/call', ['name' => 'models.create', 'arguments' => ['kind' => 'collection']]);
    $missing = mcpLegacy($paths, $secret, 'tools/call', ['name' => 'records.get', 'arguments' => ['id' => '01a2036d-61a9-73ae-b14f-8ed7ef5a4f89']]);

    expect($denied->getStatusCode())->toBe(200)
        ->and(json($denied, 'result.isError'))->toBeTrue()
        ->and(json($denied, 'result.structuredContent'))->toBe(['status' => 403, 'detail' => 'You may not run this operation.', 'reason' => 'read_only'])
        ->and(jsonText($denied, 'result.content.0.text'))->toContain('"reason":"read_only"')
        // A tool the token is not offered is refused by the engine all the same.
        ->and(json($forbidden, 'result.structuredContent'))->toBe(['status' => 403, 'detail' => 'You may not run this operation.', 'reason' => 'forbidden'])
        ->and(json($invalid, 'result.isError'))->toBeTrue()
        ->and(json($invalid, 'result.structuredContent.status'))->toBe(422)
        ->and(json($invalid, 'result.structuredContent.errors'))->toMatchArray(['apiKey' => 'required', 'label' => 'required'])
        ->and(json($missing, 'result.structuredContent.status'))->toBe(404)
        // Naming no tool, or one that does not exist, is an error of the protocol.
        ->and(json(mcpLegacy($paths, $secret, 'tools/call', ['name' => 'models.explode']), 'error'))->toBe(['code' => -32602, 'message' => 'Unknown tool: models.explode'])
        ->and(json(mcpLegacy($paths, $secret, 'tools/call', ['arguments' => (object) []]), 'error.code'))->toBe(-32602)
        ->and(json(mcpLegacy($paths, $secret, 'tools/call', ['name' => 'me.get', 'arguments' => ['a', 'b']]), 'error.code'))->toBe(-32602);
});

it('lets an agent finish an update in maintenance mode, and holds back its other tools', function (): void {
    [$paths, $secret] = mcpInstallation('admin');
    (new Container($paths))->maintenance()->enter(new DateTimeImmutable(), 'update');

    $held = mcpLegacy($paths, $secret, 'tools/call', ['name' => 'schema.get']);
    $status = mcpLegacy($paths, $secret, 'tools/call', ['name' => 'updates.status']);

    expect($held->getStatusCode())->toBe(200)
        ->and(json($held, 'result.isError'))->toBeTrue()
        ->and(json($held, 'result.structuredContent'))->toBe(['status' => 503, 'detail' => 'Croon is being updated. Try again in a minute.', 'reason' => 'maintenance'])
        ->and(json($status, 'result.isError'))->toBeFalse()
        ->and(json($status, 'result.structuredContent.maintenance'))->toBe('update')
        ->and(mcpTools($paths, $secret))->toContain('updates.run');
});

it('serves the revision without a handshake, where each request names its version', function (): void {
    [$paths, $secret] = mcpInstallation();
    $discover = mcpModern($paths, $secret, 'server/discover');
    $list = mcpModern($paths, $secret, 'tools/list');
    $call = mcpModern($paths, $secret, 'tools/call', ['name' => 'models.create', 'arguments' => ['apiKey' => 'article', 'kind' => 'collection', 'label' => 'Article']]);
    $server = ['io.modelcontextprotocol/serverInfo' => ['name' => 'croon', 'title' => 'Croon', 'version' => Application::VERSION]];

    expect($discover->getStatusCode())->toBe(200)
        ->and(json($discover, 'id'))->toBe('call-1')
        ->and(body($discover)['result'] ?? null)->toMatchArray([
            'resultType' => 'complete',
            'supportedVersions' => ['2026-07-28'],
            'ttlMs' => 300000,
            'cacheScope' => 'public',
            '_meta' => $server,
        ])
        ->and((string) $discover->getContent())->toContain('"capabilities":{"tools":{}}')
        ->and(body($list)['result'] ?? null)->toMatchArray(['resultType' => 'complete', 'ttlMs' => 300000, 'cacheScope' => 'private', '_meta' => $server])
        ->and(array_column(is_array(json($list, 'result.tools')) ? json($list, 'result.tools') : [], 'name'))->toBe(mcpTools($paths, $secret))
        ->and(body($call)['result'] ?? null)->toMatchArray(['resultType' => 'complete', 'isError' => false, '_meta' => $server])
        ->and(json($call, 'result.structuredContent.model.apiKey'))->toBe('article');
});

it('refuses requests of that revision whose headers and body disagree', function (): void {
    [$paths, $secret] = mcpInstallation();
    $call = ['name' => 'me.get', 'arguments' => (object) []];
    $unsupported = mcpModern($paths, $secret, 'tools/list', version: '2027-01-01');
    $unknown = mcpModern($paths, $secret, 'resources/list');
    $bare = mcp(
        $paths,
        $secret,
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'],
        ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'tools/list'],
    );
    $noCapabilities = mcp(
        $paths,
        $secret,
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28']]],
        ['HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28', 'HTTP_MCP_METHOD' => 'tools/list'],
    );

    expect($unsupported->getStatusCode())->toBe(400)
        ->and(json($unsupported, 'error'))->toBe([
            'code' => -32022,
            'message' => 'Unsupported protocol version',
            'data' => ['supported' => ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'], 'requested' => '2027-01-01'],
        ])
        ->and(mcpModern($paths, $secret, 'tools/list', server: ['HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25'])->getStatusCode())->toBe(400)
        ->and(json(mcpModern($paths, $secret, 'tools/list', server: ['HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25']), 'error.code'))->toBe(-32020)
        ->and(json(mcpModern($paths, $secret, 'tools/list', server: ['HTTP_MCP_METHOD' => 'tools/call']), 'error.code'))->toBe(-32020)
        ->and(json(mcpModern($paths, $secret, 'tools/call', $call, ['HTTP_MCP_NAME' => 'schema.get']), 'error.code'))->toBe(-32020)
        ->and(json(mcpModern($paths, $secret, 'tools/call', $call), 'result.isError'))->toBeFalse()
        // A header alone, naming a version that is not served.
        ->and(json(mcp($paths, $secret, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['HTTP_MCP_PROTOCOL_VERSION' => '2024-11-05']), 'error.data.requested'))->toBe('2024-11-05')
        ->and($bare->getStatusCode())->toBe(400)
        ->and(json($bare, 'error.code'))->toBe(-32602)
        ->and(json($noCapabilities, 'error.code'))->toBe(-32602)
        ->and($unknown->getStatusCode())->toBe(404)
        ->and(json($unknown, 'error.code'))->toBe(-32601)
        ->and(json(mcpModern($paths, $secret, 'tools/call', ['name' => 'models.explode']), 'error.code'))->toBe(-32602)
        ->and(mcpModern($paths, $secret, 'tools/call', ['name' => 'models.explode'])->getStatusCode())->toBe(400);
});

it('refuses what is not one JSON-RPC message', function (): void {
    [$paths, $secret] = mcpInstallation();
    $batch = mcp($paths, $secret, '[{"jsonrpc":"2.0","id":1,"method":"ping"}]');

    expect(mcp($paths, $secret, '{not json')->getStatusCode())->toBe(400)
        ->and(json(mcp($paths, $secret, '{not json'), 'error.code'))->toBe(-32700)
        ->and($batch->getStatusCode())->toBe(400)
        ->and(json($batch, 'error.code'))->toBe(-32600)
        ->and(json(mcp($paths, $secret, ['id' => 1, 'method' => 'ping']), 'error.code'))->toBe(-32600)
        ->and(json(mcp($paths, $secret, ['jsonrpc' => '2.0', 'id' => 1.5, 'method' => 'ping']), 'error.code'))->toBe(-32600)
        ->and(json(mcp($paths, $secret, ['jsonrpc' => '2.0', 'id' => null, 'method' => 'ping']), 'error.code'))->toBe(-32600)
        ->and(json(mcp($paths, $secret, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => 'none']), 'error.code'))->toBe(-32602);
});

it('delivers what a tool call queued once the response is sent, as the admin API does', function (): void {
    $hooks = WebhookHarness::create();
    $webhook = $hooks->webhook();
    $secret = jsonText($hooks->operation('tokens.create', ['name' => 'Agent', 'role' => 'admin']), 'secret');
    $application = new Application($hooks->container());
    $request = Request::create('/api/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret], content: json_encode([
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'webhooks.test', 'arguments' => ['id' => $webhook]],
    ], JSON_THROW_ON_ERROR));

    $response = $application->handle($request);
    $application->terminate($request);

    expect(json($response, 'result.isError'))->toBeFalse()
        ->and($hooks->transport->requests)->toHaveCount(1);
});
