<?php

declare(strict_types=1);

use Croon\Packages\PackageRecord;
use Croon\Support\JsonObjects;
use Croon\Tests\Support\ContentFixture;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/** A value with every object an array cannot tell from a list. */
const JSON_OBJECTS = '{"empty":{},"list":[],"numbered":{"0":"a","1":"b"},"nested":[{},{"1":{},"0":[]}]}';

/**
 * The fixture's content with a JSON field in news, shared and translated,
 * and in a block of its `sections`.
 *
 * @return array{0: ContentFixture, 1: string} the fixture and the block model's ID
 */
function jsonContent(): array
{
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'data', 'type' => 'json', 'label' => 'Data']);
    $content->addField($content->newsModel, ['apiKey' => 'words', 'type' => 'json', 'label' => 'Words', 'localized' => true]);
    $block = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'widget', 'kind' => 'block', 'label' => 'Widget']), 'model.id');
    $content->addField($block, ['apiKey' => 'options', 'type' => 'json', 'label' => 'Options']);
    $content->addField($block, ['apiKey' => 'note', 'type' => 'text', 'label' => 'Note']);
    $content->addField($content->newsModel, ['apiKey' => 'sections', 'type' => 'blocks', 'label' => 'Sections', 'settings' => ['models' => [$block]]]);

    return [$content, $block];
}

/**
 * The values that hold `JSON_OBJECTS` in every field of `jsonContent()`.
 *
 * @return array<string, mixed>
 */
function jsonValues(string $block): array
{
    $value = json_decode(JSON_OBJECTS);

    return [
        'title' => ['ca' => 'Hola', 'en' => 'Hello'],
        'data' => $value,
        'words' => ['ca' => $value, 'en' => (object) []],
        // Without an ID, which is made on save; the second has no values.
        'sections' => [['type' => $block, 'values' => ['options' => $value]], ['type' => $block, 'values' => (object) []]],
    ];
}

/** How many times `JSON_OBJECTS` is in the body as it was sent. */
function exactObjects(Response $response): int
{
    return substr_count((string) $response->getContent(), JSON_OBJECTS);
}

it('keeps every object of a JSON field, from the admin API to the site', function (): void {
    [$content, $block] = jsonContent();
    $created = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => jsonValues($block), 'publish' => true]);
    $id = jsonText($created, 'record.id');
    $token = $content->contentToken();

    // Both versions of the three fields.
    expect($created->getStatusCode())->toBe(200)
        ->and(exactObjects($created))->toBe(6)
        ->and((string) $created->getContent())->toContain('"en":{}')
        ->and(exactObjects(operation($content->paths, $content->session, 'records.get', ['id' => $id])))->toBe(6)
        ->and(exactObjects($content->get("/api/content/news/{$id}", $token)))->toBe(3)
        ->and(exactObjects($content->get('/api/content/news?locale=en', $token)))->toBe(2)
        ->and(exactObjects($content->get('/api/sync', $token)))->toBe(3);
});

it('takes the JSON value it served back as unchanged', function (): void {
    [$content, $block] = jsonContent();
    $id = $content->record($content->newsModel, jsonValues($block));
    $read = JsonObjects::decode((string) operation($content->paths, $content->session, 'records.get', ['id' => $id])->getContent(), 64);
    $draft = is_array($read) && is_array($read['record'] ?? null) ? JsonObjects::open($read['record']['draft'] ?? null) : null;
    $updated = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => $draft]);

    expect(json($updated, 'record.status'))->toBe('published')
        ->and(exactObjects($updated))->toBe(6);
});

it('sees an object that becomes a list as a change', function (): void {
    [$content] = jsonContent();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'data' => ['a' => (object) ['0' => 1]]]);
    $updated = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['data' => ['a' => [1]]]]);

    expect(json($updated, 'record.status'))->toBe('changed')
        ->and((string) $updated->getContent())->toContain('"draft":{"title":{"ca":"Hola","en":"Hello"},"featured":false,"data":{"a":[1]}}');
});

it('keeps an empty object as a value, and clears with null, an empty text, or an empty list', function (mixed $cleared): void {
    [$content] = jsonContent();
    $id = $content->record($content->newsModel, ['data' => (object) []], publish: false);

    expect((string) operation($content->paths, $content->session, 'records.get', ['id' => $id])->getContent())->toContain('"data":{}')
        ->and(json(operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['data' => $cleared]]), 'record.draft'))->toBe(['featured' => false]);
})->with([null, '', [[]]]);

it('keeps the objects agents send, of revisions brought back, and of packages', function (): void {
    [$content, $block] = jsonContent();
    $token = jsonText(operation($content->paths, $content->session, 'tokens.create', ['name' => 'Agent', 'role' => Role::Admin->value]), 'secret');
    $called = request('POST', '/api/mcp', $content->paths->root, ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25'], json_encode([
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'records.create', 'arguments' => ['modelId' => $content->newsModel, 'values' => jsonValues($block), 'response' => 'record']],
    ], JSON_THROW_ON_ERROR));
    $text = jsonText($called, 'result.content.0.text');
    $result = json_decode($text, true);
    $id = is_array($result) && is_array($result['record'] ?? null) && is_string($result['record']['id'] ?? null) ? $result['record']['id'] : '';

    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['data' => ['other' => 1], 'words' => ['ca' => null], 'sections' => []]]);
    $revisions = json(operation($content->paths, $content->session, 'records.revisions', ['id' => $id]), 'revisions');
    $first = is_array($revisions) ? end($revisions) : null;
    $restored = operation($content->paths, $content->session, 'records.restoreRevision', ['id' => is_array($first) ? $first['id'] : '', 'version' => versionOf($content->paths, $id)]);

    $record = testContainer($content->paths)->records()->find($id) ?? throw new LogicException('No record.');
    $line = json_decode(json_encode(PackageRecord::toArray($record), JSON_THROW_ON_ERROR), true);

    expect(substr_count($text, JSON_OBJECTS))->toBe(3)
        ->and($restored->getStatusCode())->toBe(200)
        ->and(exactObjects($restored))->toBe(3)
        ->and(PackageRecord::read($line)?->draft)->toBe($record->draft);
});

it('keeps the objects of a copy of a record', function (): void {
    [$content, $block] = jsonContent();
    $id = $content->record($content->newsModel, jsonValues($block));

    expect(exactObjects(operation($content->paths, $content->session, 'records.duplicate', ['id' => $id])))->toBe(3);
});

it('reads the objects of other fields as it always did', function (): void {
    [$content, $block] = jsonContent();
    $created = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => [
        'title' => (object) [],
        'tags' => (object) ['0' => 'red'],
        'sections' => (object) ['0' => ['type' => $block, 'values' => ['note' => 'Hi']]],
    ]]);

    expect($created->getStatusCode())->toBe(200)
        ->and(json($created, 'record.draft.tags'))->toBe(['red'])
        ->and(json($created, 'record.draft.sections.0.values'))->toBe(['note' => 'Hi'])
        ->and(json(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => (object) ['0' => 1]]), 'errors'))->toBe(['values' => 'invalid']);
});
