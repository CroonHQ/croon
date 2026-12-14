<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Paths;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** The languages of the long record: as many as croon.dev's. */
const BUDGET_LOCALES = ['en', 'ca', 'es', 'fr', 'it', 'de', 'pt'];

/**
 * An installation in seven languages with ten long docs (a 20 KB body in
 * each language, so about 140 KB of values a version), published, the last
 * nine linking to the first and all with the same cover, and an admin API
 * token for an agent.
 *
 * @return array{Paths, string, string, list<string>, string} the installation, the token's secret, the model, the records, and the cover
 */
function budgetInstallation(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    operation($paths, $session, 'locales.update', ['locales' => array_map(static fn(string $code): array => ['code' => $code, 'name' => strtoupper($code), 'status' => 'public'], BUDGET_LOCALES)]);
    $model = jsonText(operation($paths, $session, 'models.create', ['apiKey' => 'doc', 'kind' => 'collection', 'label' => 'Docs']), 'model.id');

    foreach (['title' => 'text', 'summary' => 'text', 'body' => 'longText'] as $apiKey => $type) {
        operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => $apiKey, 'type' => $type, 'label' => ucfirst($apiKey), 'localized' => true]);
    }

    operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'related', 'type' => 'relation', 'label' => 'Related', 'settings' => ['models' => [$model]]]);
    operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $cover = MediaFiles::asset($paths, $session, 'cover.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>');

    $paragraph = "Croon installs on conventional PHP hosting and keeps its schema in files: l'instal·lació, la configuració. ";
    $body = str_repeat($paragraph, (int) ceil(20_480 / strlen($paragraph)));
    $records = [];

    foreach (range(1, 10) as $number) {
        $records[] = jsonText(operation($paths, $session, 'records.create', ['modelId' => $model, 'publish' => true, 'values' => [
            'title' => array_fill_keys(BUDGET_LOCALES, "Doc {$number}"),
            'summary' => array_fill_keys(BUDGET_LOCALES, 'What the document explains, in one sentence.'),
            'body' => array_fill_keys(BUDGET_LOCALES, $body),
            'related' => $records[0] ?? null,
            'cover' => $cover,
        ]]), 'record.id');
    }

    return [$paths, jsonText(operation($paths, $session, 'tokens.create', ['name' => 'Agent', 'role' => 'admin']), 'secret'), $model, $records, $cover];
}

/**
 * A message to the MCP endpoint, as an agent's client sends it.
 *
 * @param  array<string, mixed>  $params
 */
function budgetMcp(Paths $paths, string $secret, string $method, array $params = []): Response
{
    $request = Request::create('/api/mcp', 'POST', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret, 'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25'], content: json_encode(
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params],
        JSON_THROW_ON_ERROR,
    ));
    $request->headers->set('Content-Type', 'application/json');

    return (new Application($paths->root))->handle($request);
}

/**
 * The bytes of the text an agent reads from a tool's answer (its
 * `structuredContent` repeats it for clients that read objects), after
 * checking the call worked.
 *
 * @param  array<string, mixed>  $arguments
 */
function budgetBytes(Paths $paths, string $secret, string $tool, array $arguments): int
{
    $response = budgetMcp($paths, $secret, 'tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);

    expect(json($response, 'result.isError'))->toBeFalse((string) $response->getContent());

    return strlen(jsonText($response, 'result.content.0.text'));
}

it('keeps what agents read about long records within budget', function (): void {
    [$paths, $secret, $model, $records, $cover] = budgetInstallation();
    $id = $records[0];
    $edit = [['field' => 'title', 'locale' => 'ca', 'find' => 'Doc', 'replace' => 'Document']];
    // Two versions of seven 20 KB bodies: what a whole record weighs.
    $whole = budgetBytes($paths, $secret, 'records.get', ['id' => $id, 'versions' => 'both']);

    expect($whole)->toBeGreaterThan(280_000)
        // Saves answer a summary: about 300 bytes, whatever the record weighs.
        ->and(budgetBytes($paths, $secret, 'records.update', ['id' => $id, 'version' => versionOf($paths, $id), 'values' => ['summary' => ['en' => 'Shorter.']]]))->toBeLessThan(1_000)
        ->and(budgetBytes($paths, $secret, 'records.patch', ['id' => $id, 'edits' => $edit]))->toBeLessThan(1_000)
        ->and(budgetBytes($paths, $secret, 'records.publish', ['id' => $id]))->toBeLessThan(1_000)
        ->and(budgetBytes($paths, $secret, 'records.unpublish', ['id' => $id]))->toBeLessThan(1_000)
        ->and(budgetBytes($paths, $secret, 'records.duplicate', ['id' => $id]))->toBeLessThan(1_000)
        ->and(budgetBytes($paths, $secret, 'records.removeLocale', ['id' => $id, 'version' => versionOf($paths, $id), 'locale' => 'pt']))->toBeLessThan(1_000)
        ->and(budgetBytes($paths, $secret, 'records.addLocale', ['id' => $id, 'version' => versionOf($paths, $id), 'locale' => 'pt']))->toBeLessThan(1_000)
        // A list of ten answers titles, not values: about 3 KB.
        ->and(budgetBytes($paths, $secret, 'records.list', ['modelId' => $model, 'limit' => 10]))->toBeLessThan(5_000)
        ->and(budgetBytes($paths, $secret, 'dashboard.get', []))->toBeLessThan(6_000)
        // So do the records that link to a record or use an asset.
        ->and(budgetBytes($paths, $secret, 'records.links', ['id' => $id]))->toBeLessThan(5_000)
        ->and(budgetBytes($paths, $secret, 'assets.usage', ['id' => $cover]))->toBeLessThan(5_000)
        // A read answers the draft, and only what is asked for: one language of one field.
        ->and(budgetBytes($paths, $secret, 'records.get', ['id' => $id]))->toBeLessThan((int) ($whole * 0.55))
        ->and(budgetBytes($paths, $secret, 'records.get', ['id' => $id, 'fields' => ['body'], 'locales' => ['ca']]))->toBeLessThan(22_000)
        ->and(budgetBytes($paths, $secret, 'records.get', ['id' => $id, 'fields' => ['title', 'summary']]))->toBeLessThan(2_000);

    $links = budgetMcp($paths, $secret, 'tools/call', ['name' => 'records.links', 'arguments' => ['id' => $id]]);
    $usage = budgetMcp($paths, $secret, 'tools/call', ['name' => 'assets.usage', 'arguments' => ['id' => $cover]]);

    expect(json($links, 'result.structuredContent.total'))->toBe(9)
        ->and(json($links, 'result.structuredContent.links.0.title'))->toStartWith('Doc ')
        // The ten docs and the duplicate made above.
        ->and(json($usage, 'result.structuredContent.total'))->toBe(11);
});

it('tells agents what their calls default to, and leaves the admin API as it was', function (): void {
    [$paths, $secret, , $records] = budgetInstallation();
    $tools = json(budgetMcp($paths, $secret, 'tools/list'), 'result.tools');
    $descriptions = array_column(is_array($tools) ? $tools : [], 'description', 'name');
    $whole = operation($paths, $secret, 'records.update', ['id' => $records[0], 'version' => versionOf($paths, $records[0]), 'values' => []]);

    expect($descriptions['records.update'] ?? null)->toEndWith('Here it defaults to `response: "summary"`; send another value for more.')
        ->and($descriptions['records.get'] ?? null)->toContain('`versions: "draft"`')
        ->and($descriptions['records.list'] ?? null)->toContain('`fields: []`')
        ->and($descriptions['schema.get'] ?? null)->not->toContain('defaults to')
        ->and(json($whole, 'record.draft.title.ca'))->toBe('Doc 1')
        ->and(json($whole, 'editors'))->toBeArray();
});
