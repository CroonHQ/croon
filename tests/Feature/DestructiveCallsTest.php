<?php

declare(strict_types=1);

use Croon\Auth\Actor;
use Croon\Config\Environment;
use Croon\Operations\Destructive;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Paths;
use Croon\Safeguards\Confirmation;
use Croon\Safeguards\ConfirmationCodes;
use Croon\Safeguards\ConfirmationRequired;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An installation in `$environment` with an admin signed in, three
 * models, and an API token whose destructive calls are held as
 * `$destructive` says.
 *
 * @return array{paths: Paths, admin: string, agent: string, article: string, page: string, author: string}
 */
function guardedInstallation(Environment $environment = Environment::Production, string $destructive = 'ask'): array
{
    $paths = TemporaryInstallation::create(installed: true, environment: $environment);
    createUser($paths, Role::Admin);
    $admin = signIn($paths);
    $model = static fn(string $apiKey): string => jsonText(
        operation($paths, $admin, 'models.create', ['apiKey' => $apiKey, 'kind' => 'collection', 'label' => ucfirst($apiKey)]),
        'model.id',
    );

    return [
        'paths' => $paths,
        'admin' => $admin,
        'article' => $model('article'),
        'page' => $model('page'),
        'author' => $model('author'),
        'agent' => jsonText(operation($paths, $admin, 'tokens.create', ['name' => 'Agent', 'role' => 'developer', 'destructive' => $destructive]), 'secret'),
    ];
}

/**
 * API names of the models the installation has, in alphabetical order.
 *
 * @return list<string>
 */
function guardedModels(Paths $paths, string $credentials): array
{
    $models = json(operation($paths, $credentials, 'schema.get'), 'models');
    $names = is_array($models) ? array_values(array_filter(array_column($models, 'apiKey'), is_string(...))) : [];
    sort($names);

    return $names;
}

/**
 * Calls a tool as an agent's client does: one of the revisions with a
 * handshake, or, with `$capabilities`, of the revision whose requests
 * declare what the client can do.
 *
 * @param  array<string, mixed>  $arguments
 * @param  array<string, mixed>|null  $capabilities
 * @param  array<string, mixed>  $params  further members of the call, such as the answers to a question
 */
function toolCall(Paths $paths, string $secret, string $name, array $arguments, ?array $capabilities = null, array $params = []): Response
{
    $modern = $capabilities === null ? [] : ['_meta' => [
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => (object) $capabilities,
    ]];

    return request(
        'POST',
        '/api/mcp',
        $paths->root,
        server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret] + ($capabilities === null ? [] : [
            'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
            'HTTP_MCP_METHOD' => 'tools/call',
            'HTTP_MCP_NAME' => $name,
        ]),
        json: json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => (object) $arguments] + $params + $modern,
        ], JSON_THROW_ON_ERROR),
    );
}

/**
 * How the endpoint offers a tool to a token: its annotations and the
 * names of its arguments.
 *
 * @return array{annotations: mixed, arguments: list<string>}
 */
function listedTool(Paths $paths, string $secret, string $name): array
{
    $response = request('POST', '/api/mcp', $paths->root, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret], json: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
    $tools = json($response, 'result.tools');
    $tool = array_column(is_array($tools) ? $tools : [], null, 'name')[$name] ?? [];
    $schema = is_array($tool) && is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : [];

    return [
        'annotations' => is_array($tool) ? $tool['annotations'] ?? null : null,
        'arguments' => array_map(strval(...), array_keys(is_array($schema['properties'] ?? null) ? $schema['properties'] : [])),
    ];
}

/**
 * A column of the items an operation lists under `$key`, by another.
 *
 * @return array<mixed>
 */
function listedColumn(Response $response, string $key, string $column, string $index): array
{
    $items = json($response, $key);

    return array_column(is_array($items) ? $items : [], $column, $index);
}

it('holds an agent\'s destructive calls outside development as its token says', function (): void {
    ['paths' => $paths, 'admin' => $admin, 'agent' => $never, 'article' => $article, 'page' => $page] = guardedInstallation(destructive: 'never');
    $always = jsonText(operation($paths, $admin, 'tokens.create', ['name' => 'Deploy', 'role' => 'developer', 'destructive' => 'always']), 'secret');
    $refused = operation($paths, $never, 'models.delete', ['id' => $article]);

    expect($refused->getStatusCode())->toBe(403)
        ->and(json($refused, 'reason'))->toBe('destructive_never')
        // What is not destructive runs as before.
        ->and(operation($paths, $never, 'models.update', ['id' => $article, 'label' => 'Articles'])->getStatusCode())->toBe(200)
        ->and(operation($paths, $always, 'models.delete', ['id' => $article])->getStatusCode())->toBe(200)
        // People are never held.
        ->and(operation($paths, $admin, 'models.delete', ['id' => $page])->getStatusCode())->toBe(200)
        ->and(guardedModels($paths, $admin))->toBe(['author'])
        ->and(listedColumn(operation($paths, $admin, 'tokens.list'), 'tokens', 'destructive', 'name'))->toBe(['Deploy' => 'always', 'Agent' => 'never'])
        ->and(json(operation($paths, $admin, 'tokens.create', ['name' => 'Odd', 'role' => 'developer', 'destructive' => 'sometimes']), 'errors'))->toBe(['destructive' => 'invalid']);

    ['paths' => $paths, 'admin' => $admin, 'agent' => $agent, 'article' => $article] = guardedInstallation(Environment::Development, 'never');

    expect(operation($paths, $agent, 'models.delete', ['id' => $article])->getStatusCode())->toBe(200)
        ->and(guardedModels($paths, $admin))->toBe(['author', 'page']);
});

it('tells a client with nobody to ask that the call needs a person', function (): void {
    ['paths' => $paths, 'admin' => $admin, 'agent' => $agent, 'article' => $article] = guardedInstallation(Environment::Staging);
    $refused = operation($paths, $agent, 'models.delete', ['id' => $article]);
    $log = listedColumn(operation($paths, $admin, 'operations.list'), 'entries', 'error', 'operation');

    expect($refused->getStatusCode())->toBe(403)
        ->and(json($refused, 'reason'))->toBe('confirmation_unavailable')
        ->and(guardedModels($paths, $admin))->toBe(['article', 'author', 'page'])
        ->and($log['models.delete'] ?? null)->toBe('confirmation_unavailable')
        // What the engine would refuse anyway is refused for its own reason first.
        ->and(operation($paths, $agent, 'models.delete', [])->getStatusCode())->toBe(422);
});

it('asks through the agent when its client cannot show a question', function (): void {
    ['paths' => $paths, 'admin' => $admin, 'agent' => $agent, 'article' => $article, 'page' => $page] = guardedInstallation();
    $other = jsonText(operation($paths, $admin, 'tokens.create', ['name' => 'Other', 'role' => 'developer']), 'secret');

    $refused = toolCall($paths, $agent, 'models.delete', ['id' => $article]);
    $code = jsonText($refused, 'result.structuredContent.confirmation');
    $delete = static fn(string $secret, string $id, string $with): mixed => json(
        toolCall($paths, $secret, 'models.delete', ['id' => $id, '_confirmation' => $with]),
        'result.structuredContent.reason',
    );

    expect(json($refused, 'result.isError'))->toBeTrue()
        ->and(json($refused, 'result.structuredContent'))->toMatchArray(['status' => 409, 'reason' => 'destructive_confirmation', 'expiresIn' => 600])
        ->and(jsonText($refused, 'result.structuredContent.detail'))->toContain('delete the model “Article”', 'Ask the person you work for', '_confirmation')
        ->and(jsonText($refused, 'result.structuredContent.consequence'))->toStartWith('delete the model “Article”')
        ->and($code)->toStartWith('crc_')
        // A code is good for its call, from its token, as it was issued.
        ->and($delete($agent, $page, $code))->toBe('destructive_confirmation')
        ->and($delete($other, $article, $code))->toBe('destructive_confirmation')
        ->and($delete($agent, $article, $code . 'x'))->toBe('destructive_confirmation')
        ->and($delete($agent, $article, 'crc_made.up'))->toBe('destructive_confirmation')
        ->and(guardedModels($paths, $admin))->toBe(['article', 'author', 'page'])
        ->and(json(toolCall($paths, $agent, 'models.delete', ['id' => $article, '_confirmation' => $code]), 'result.isError'))->toBeFalse()
        ->and(guardedModels($paths, $admin))->toBe(['author', 'page'])
        // A client of the newest revision that shows no questions is asked the same way.
        ->and(json(toolCall($paths, $agent, 'models.delete', ['id' => $page], []), 'result'))->toMatchArray(['resultType' => 'complete', 'isError' => true]);
});

it('asks the person in the conversation when the client can show a question', function (): void {
    ['paths' => $paths, 'admin' => $admin, 'agent' => $agent, 'article' => $article, 'page' => $page, 'author' => $author] = guardedInstallation();
    $asks = ['elicitation' => (object) []];

    $question = toolCall($paths, $agent, 'models.delete', ['id' => $article], $asks);
    $state = jsonText($question, 'result.requestState');
    $answer = static fn(string $action, array $content = []): array => [
        'inputResponses' => ['confirm' => ['action' => $action] + ($content === [] ? [] : ['content' => $content])],
        'requestState' => $state,
    ];

    expect($question->getStatusCode())->toBe(200)
        ->and(json($question, 'result.resultType'))->toBe('input_required')
        ->and(json($question, 'result.isError'))->toBeNull()
        ->and(json($question, 'result.inputRequests.confirm.method'))->toBe('elicitation/create')
        ->and(json($question, 'result.inputRequests.confirm.params.mode'))->toBe('form')
        // The question names what would go, as the panel names it, not its ID.
        ->and(jsonText($question, 'result.inputRequests.confirm.params.message'))
        ->toStartWith('Agent wants to delete the model “Article”')
        ->toEndWith('This cannot be undone. Tick the box to let it run models.delete again for 15 minutes without asking.')
        ->and(str_contains(jsonText($question, 'result.inputRequests.confirm.params.message'), $article))->toBeFalse()
        ->and(json($question, 'result.inputRequests.confirm.params.requestedSchema'))->toBe([
            'type' => 'object',
            'properties' => ['remember' => ['type' => 'boolean', 'title' => 'Don\'t ask again for 15 minutes', 'default' => false]],
        ])
        ->and($state)->toStartWith('crc_')
        ->and(guardedModels($paths, $admin))->toBe(['article', 'author', 'page']);

    $declined = toolCall($paths, $agent, 'models.delete', ['id' => $article], $asks, $answer('decline'));
    // The answer to one question does not let another call through.
    $wrong = toolCall($paths, $agent, 'models.delete', ['id' => $page], $asks, $answer('accept'));
    $accepted = toolCall($paths, $agent, 'models.delete', ['id' => $article], $asks, $answer('accept', ['remember' => false]));

    expect(json($declined, 'result.structuredContent.reason'))->toBe('confirmation_declined')
        ->and(json($declined, 'result.isError'))->toBeTrue()
        ->and(json($wrong, 'result.resultType'))->toBe('input_required')
        ->and(json($accepted, 'result'))->toMatchArray(['resultType' => 'complete', 'isError' => false])
        ->and(guardedModels($paths, $admin))->toBe(['author', 'page'])
        // Without "do not ask again", the next call is asked about too.
        ->and(json(toolCall($paths, $agent, 'models.delete', ['id' => $page], $asks), 'result.resultType'))->toBe('input_required');
});

it('stops asking about one operation for a while when the person says so', function (): void {
    ['paths' => $paths, 'admin' => $admin, 'agent' => $agent, 'article' => $article, 'page' => $page, 'author' => $author] = guardedInstallation();
    $asks = ['elicitation' => (object) []];
    $field = jsonText(operation($paths, $admin, 'fields.create', ['modelId' => $author, 'type' => 'text', 'apiKey' => 'name', 'label' => 'Name']), 'field.id');
    $state = jsonText(toolCall($paths, $agent, 'models.delete', ['id' => $article], $asks), 'result.requestState');

    $remembered = toolCall($paths, $agent, 'models.delete', ['id' => $article], $asks, [
        'inputResponses' => ['confirm' => ['action' => 'accept', 'content' => ['remember' => true]]],
        'requestState' => $state,
    ]);

    expect(json($remembered, 'result.isError'))->toBeFalse()
        // The same operation runs without a question, from any client of this token.
        ->and(json(toolCall($paths, $agent, 'models.delete', ['id' => $page], $asks), 'result'))->toMatchArray(['resultType' => 'complete', 'isError' => false])
        ->and(guardedModels($paths, $admin))->toBe(['author'])
        // Another destructive operation is still asked about.
        ->and(json(toolCall($paths, $agent, 'fields.delete', ['modelId' => $author, 'id' => $field], $asks), 'result.resultType'))->toBe('input_required');
});

/**
 * What the person is asked when a client that shows questions calls a
 * tool, or '' when nobody is asked.
 *
 * @param  array<string, mixed>  $arguments
 */
function askedAbout(Paths $paths, string $secret, string $name, array $arguments): string
{
    $message = json(toolCall($paths, $secret, $name, $arguments, ['elicitation' => (object) []]), 'result.inputRequests.confirm.params.message');

    return is_string($message) ? $message : '';
}

it('says what each destructive call would do, naming things as the panel names them', function (): void {
    ['paths' => $paths, 'admin' => $admin, 'agent' => $agent, 'author' => $author] = guardedInstallation();
    $field = jsonText(operation($paths, $admin, 'fields.create', ['modelId' => $author, 'type' => 'text', 'apiKey' => 'name', 'label' => 'Name']), 'field.id');
    $record = jsonText(operation($paths, $admin, 'records.create', ['modelId' => $author, 'values' => ['name' => 'Ada Lovelace']]), 'record.id');
    $folder = jsonText(operation($paths, $admin, 'assetFolders.create', ['name' => 'Press']), 'folder.id');
    operation($paths, $admin, 'assetFolders.create', ['name' => '2026', 'parentId' => $folder]);
    $other = jsonText(operation($paths, $admin, 'tokens.create', ['name' => 'Other', 'role' => 'editor']), 'token.id');
    $site = jsonText(operation($paths, $admin, 'contentTokens.create', ['name' => 'Site']), 'token.id');
    $converting = jsonText(operation($paths, $admin, 'fields.convert', ['modelId' => $author, 'id' => $field, 'type' => 'slug']), 'job.id');
    $languages = [['code' => 'en', 'name' => 'English', 'status' => 'public'], ['code' => 'ca', 'name' => 'Català', 'status' => 'public']];

    expect(askedAbout($paths, $agent, 'records.delete', ['id' => $record]))->toStartWith('Agent wants to delete the record “Ada Lovelace” (Author). This cannot be undone.')
        ->and(askedAbout($paths, $agent, 'fields.delete', ['modelId' => $author, 'id' => $field]))->toStartWith('Agent wants to delete the field “Name” (name) of the model “Author”.')
        ->and(askedAbout($paths, $agent, 'models.delete', ['id' => $author, 'deleteRecords' => true, 'confirm' => 'author']))->toStartWith('Agent wants to delete the model “Author” (author) and its 1 record.')
        // A folder's assets are moved up, not deleted, and the question says so.
        ->and(askedAbout($paths, $agent, 'assetFolders.delete', ['id' => $folder]))->toStartWith('Agent wants to delete the folder “Press” and move its 1 subfolder up to its parent.')
        ->and(askedAbout($paths, $agent, 'locales.update', ['locales' => $languages]))->toStartWith('Agent wants to add the language ca (Català).')
        ->and(askedAbout($paths, $agent, 'tokens.revoke', ['id' => $other]))->toStartWith('Agent wants to revoke the API token “Other”')
        ->and(askedAbout($paths, $agent, 'contentTokens.revoke', ['id' => $site]))->toStartWith('Agent wants to revoke the content token “Site”')
        ->and(askedAbout($paths, $agent, 'jobs.confirm', ['id' => $converting]))->toStartWith('Agent wants to convert the field “Name” of “Author” from text to slug in 1 record.');
});

it('asks nobody about what the token may not see or touch', function (): void {
    ['paths' => $paths, 'admin' => $admin, 'author' => $author, 'page' => $page, 'agent' => $developer] = guardedInstallation();
    operation($paths, $admin, 'fields.create', ['modelId' => $author, 'type' => 'text', 'apiKey' => 'name', 'label' => 'Name']);
    $record = jsonText(operation($paths, $admin, 'records.create', ['modelId' => $author, 'values' => ['name' => 'Ada Lovelace']]), 'record.id');
    $role = static fn(string $name, array $permissions, ?array $models): string => jsonText(
        operation($paths, $admin, 'roles.create', ['name' => $name, 'permissions' => $permissions, 'scope' => ['models' => $models, 'locales' => null]]),
        'role.id',
    );
    $secret = static fn(string $role): string => jsonText(operation($paths, $admin, 'tokens.create', ['name' => 'Limited', 'role' => $role]), 'secret');
    $pages = $secret($role('Pages', ['content.manage'], [['modelId' => $page, 'actions' => ['read', 'create', 'edit', 'publish', 'delete']]]));
    $keys = $secret($role('Keys', ['tokens.manage'], null));
    $developerId = listedColumn(operation($paths, $admin, 'tokens.list'), 'tokens', 'id', 'name')['Agent'] ?? '';
    $asks = ['elicitation' => (object) []];

    $hidden = toolCall($paths, $pages, 'records.delete', ['id' => $record], $asks);
    $tooHigh = toolCall($paths, $keys, 'tokens.revoke', ['id' => $developerId], $asks);

    // A record outside the token's models is missing for it: its title is never shown.
    expect(json($hidden, 'result'))->toMatchArray(['resultType' => 'complete', 'isError' => true])
        ->and(json($hidden, 'result.structuredContent.status'))->toBe(404)
        ->and(str_contains((string) $hidden->getContent(), 'Ada Lovelace'))->toBeFalse()
        ->and(json($tooHigh, 'result.structuredContent'))->toMatchArray(['status' => 403, 'reason' => 'role_too_high'])
        ->and(str_contains((string) $tooHigh->getContent(), 'inputRequests'))->toBeFalse()
        // What does not exist is answered as missing, with no question.
        ->and(json(toolCall($paths, $developer, 'assets.delete', ['id' => '01a2036d-61a9-73ae-b14f-8ed7ef5a4f89'], $asks), 'result.structuredContent.status'))->toBe(404)
        ->and(json(toolCall($paths, $developer, 'jobs.confirm', ['id' => '01a2036d-61a9-73ae-b14f-8ed7ef5a4f89'], $asks), 'result.structuredContent.status'))->toBe(404)
        ->and(json(toolCall($paths, $developer, 'packages.import', ['id' => '01a2036d-61a9-73ae-b14f-8ed7ef5a4f89'], $asks), 'result.structuredContent.status'))->toBe(404)
        ->and(json(toolCall($paths, $developer, 'packages.delete', ['file' => 'package-20261122-100000-abcdef.zip'], $asks), 'result.structuredContent.status'))->toBe(404);
});

it('cuts a long title so the rest of the question stays in sight', function (): void {
    ['paths' => $paths, 'admin' => $admin, 'agent' => $agent, 'author' => $author] = guardedInstallation();
    operation($paths, $admin, 'fields.create', ['modelId' => $author, 'type' => 'text', 'apiKey' => 'name', 'label' => 'Name']);
    $record = jsonText(operation($paths, $admin, 'records.create', ['modelId' => $author, 'values' => ['name' => str_repeat('Ada ', 200)]]), 'record.id');
    $message = askedAbout($paths, $agent, 'records.delete', ['id' => $record]);

    expect($message)->toContain('…. This cannot be undone.')
        ->and(mb_strlen($message))->toBeLessThan(450);
});

it('asks nobody to confirm a call that names nothing', function (): void {
    ['paths' => $paths, 'agent' => $agent] = guardedInstallation();
    $missing = toolCall($paths, $agent, 'models.delete', ['id' => 'm_aaaaaaaaaaaa'], ['elicitation' => (object) []]);

    expect(json($missing, 'result'))->toMatchArray(['resultType' => 'complete', 'isError' => true])
        ->and(json($missing, 'result.structuredContent.status'))->toBe(404);
});

it('tells agents to make the calls a person confirms one at a time', function (): void {
    ['paths' => $paths, 'agent' => $agent] = guardedInstallation();
    ['paths' => $development, 'agent' => $free] = guardedInstallation(Environment::Development);
    $described = static function (Paths $paths, string $secret, string $name): string {
        $response = request('POST', '/api/mcp', $paths->root, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret], json: '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        $tools = json($response, 'result.tools');
        $description = array_column(is_array($tools) ? $tools : [], 'description', 'name')[$name] ?? '';

        return is_string($description) ? $description : '';
    };
    $initialize = request('POST', '/api/mcp', $paths->root, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $agent], json: '{"jsonrpc":"2.0","id":0,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}');

    expect($described($paths, $agent, 'records.delete'))->toEndWith('make these calls one at a time, never in parallel.')
        ->and($described($paths, $agent, 'records.create'))->not->toContain('one at a time')
        ->and($described($development, $free, 'records.delete'))->not->toContain('one at a time')
        ->and(jsonText($initialize, 'result.instructions'))->toContain('one at a time', 'name models, fields, and records as Croon does');
});

it('marks destructive tools and gives them the confirmation argument where it may be asked for', function (): void {
    ['paths' => $paths, 'agent' => $agent] = guardedInstallation();
    ['paths' => $development, 'agent' => $free] = guardedInstallation(Environment::Development);

    expect(listedTool($paths, $agent, 'models.delete'))->toBe([
        'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true],
        'arguments' => ['id', 'deleteRecords', 'confirm', '_confirmation'],
    ])
        ->and(listedTool($paths, $agent, 'models.create')['annotations'])->toBe(['readOnlyHint' => false, 'destructiveHint' => false])
        ->and(listedTool($paths, $agent, 'schema.get')['annotations'])->toBe(['readOnlyHint' => true])
        ->and(listedTool($paths, $agent, 'models.create')['arguments'])->not->toContain('_confirmation')
        // In development nothing is asked, so nothing is offered.
        ->and(listedTool($development, $free, 'models.delete')['arguments'])->not->toContain('_confirmation');
});

it('marks as destructive exactly the operations that cannot be undone, and holds each of them', function (): void {
    ['paths' => $paths, 'agent' => $agent] = guardedInstallation(Environment::Staging);
    $destructive = array_values(array_map(
        static fn(Operation $operation): string => $operation->name(),
        array_filter(testContainer($paths)->catalog('http://localhost')->all(), static fn(Operation $operation): bool => $operation instanceof Destructive),
    ));
    sort($destructive);

    expect($destructive)->toBe([
        'assetFolders.delete',
        'assets.delete',
        'backups.delete',
        'backups.restore',
        'contentTokens.revoke',
        'example.remove',
        'fields.delete',
        'jobs.confirm',
        'locales.update',
        'models.delete',
        'packages.delete',
        'packages.import',
        'records.delete',
        'samples.delete',
        'tokens.revoke',
        'updates.confirm',
        'users.delete',
    ]);

    // Each is refused for want of a person, or sooner for its own reasons (a role, an input), never run.
    foreach ($destructive as $name) {
        expect(operation($paths, $agent, $name)->getStatusCode())->toBeIn([403, 422], $name);
    }
});

it('forgets "do not ask again" after fifteen minutes', function (): void {
    ['paths' => $paths, 'agent' => $agent, 'article' => $article] = guardedInstallation();
    $container = testContainer($paths);
    $actor = $container->authenticator()->authenticate(Request::create('/', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $agent]));
    assert($actor instanceof Actor);
    $gate = $container->destructiveGate();
    $operation = $container->catalog('http://localhost')->get('models.delete');
    $now = new DateTimeImmutable('2026-11-22 10:00:00', new DateTimeZone('UTC'));
    $held = static function (DateTimeImmutable $at) use ($gate, $actor, $operation, $article): bool {
        try {
            $gate->pass(new OperationContext($actor, $at), $operation, ['id' => $article], $operation->parse(['id' => $article]), new Confirmation());

            return false;
        } catch (ConfirmationRequired) {
            return true;
        }
    };

    $gate->remember($actor, 'models.delete', $now);

    expect($held($now->modify('-1 minute')))->toBeFalse()
        ->and($held($now->modify('+14 minutes')))->toBeFalse()
        ->and($held($now->modify('+15 minutes')))->toBeTrue();
});

it('takes no answer from a client that did not say it can ask, and a cancelled question as a no', function (): void {
    ['paths' => $paths, 'admin' => $admin, 'agent' => $agent, 'article' => $article] = guardedInstallation();
    $asks = ['elicitation' => ['form' => (object) []]];
    $state = jsonText(toolCall($paths, $agent, 'models.delete', ['id' => $article], $asks), 'result.requestState');
    $answer = static fn(string $action): array => [
        'inputResponses' => ['confirm' => ['action' => $action, 'content' => ['remember' => true]]],
        'requestState' => $state,
    ];

    expect(json(toolCall($paths, $agent, 'models.delete', ['id' => $article], [], $answer('accept')), 'result.structuredContent.reason'))->toBe('destructive_confirmation')
        ->and(json(toolCall($paths, $agent, 'models.delete', ['id' => $article], null, $answer('accept')), 'result.structuredContent.reason'))->toBe('destructive_confirmation')
        // A client that takes only links is not sent a form.
        ->and(json(toolCall($paths, $agent, 'models.delete', ['id' => $article], ['elicitation' => ['url' => (object) []]]), 'result.structuredContent.reason'))->toBe('destructive_confirmation')
        ->and(json(toolCall($paths, $agent, 'models.delete', ['id' => $article], $asks, $answer('cancel')), 'result.structuredContent.reason'))->toBe('confirmation_declined')
        ->and(guardedModels($paths, $admin))->toBe(['article', 'author', 'page']);
});

it('signs codes that name their token and call and lapse after ten minutes', function (): void {
    $codes = new ConfirmationCodes('a-secret-of-the-installation');
    $now = new DateTimeImmutable('2026-11-22 10:00:00', new DateTimeZone('UTC'));
    $code = $codes->issue('token-a', 'models.delete', ['id' => 'm_a', 'confirm' => 'article'], $now);

    expect($codes->verifies($code, 'token-a', 'models.delete', ['confirm' => 'article', 'id' => 'm_a'], $now->modify('+9 minutes')))->toBeTrue()
        ->and($codes->verifies($code, 'token-a', 'models.delete', ['id' => 'm_a', 'confirm' => 'article'], $now->modify('+10 minutes')))->toBeFalse()
        ->and($codes->verifies($code, 'token-b', 'models.delete', ['id' => 'm_a', 'confirm' => 'article'], $now))->toBeFalse()
        ->and($codes->verifies($code, 'token-a', 'fields.delete', ['id' => 'm_a', 'confirm' => 'article'], $now))->toBeFalse()
        ->and($codes->verifies($code, 'token-a', 'models.delete', ['id' => 'm_b', 'confirm' => 'article'], $now))->toBeFalse()
        ->and((new ConfirmationCodes('another-secret'))->verifies($code, 'token-a', 'models.delete', ['id' => 'm_a', 'confirm' => 'article'], $now))->toBeFalse()
        ->and($codes->verifies('not a code', 'token-a', 'models.delete', [], $now))->toBeFalse();
});
