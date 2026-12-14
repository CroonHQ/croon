<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\RoleLanguagesPackage;
use Symfony\Component\HttpFoundation\Response;

/** A no-break space and a narrow one, which retyping a value loses. */
const PATCH_SPACES = "\u{00A0}…\u{202F}»";

/**
 * Runs `records.patch` on a record of the fixture.
 *
 * @param  list<mixed>  $edits
 * @param  array<string, mixed>  $options
 */
function patchRecord(ContentFixture $content, string $id, array $edits, array $options = [], ?string $credentials = null): Response
{
    return operation($content->paths, $credentials ?? $content->session, 'records.patch', ['id' => $id, 'edits' => $edits] + $options);
}

/**
 * The record's draft values as `records.get` answers them.
 *
 * @return array<mixed>
 */
function patchedDraft(ContentFixture $content, string $id): array
{
    $draft = json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'record.draft');

    return is_array($draft) ? $draft : [];
}

/**
 * Adds `sections` to news: modular content of `quote` blocks (`text`,
 * `author`) and of `columns` blocks of quotes (`items`).
 */
function patchBlocks(ContentFixture $content): void
{
    $quote = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote']), 'model.id');
    $columns = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'columns', 'kind' => 'block', 'label' => 'Columns']), 'model.id');
    assert(is_string($quote) && is_string($columns));
    $content->addField($quote, ['apiKey' => 'text', 'type' => 'longText', 'label' => 'Text']);
    $content->addField($quote, ['apiKey' => 'author', 'type' => 'text', 'label' => 'Author']);
    $content->addField($columns, ['apiKey' => 'items', 'type' => 'blocks', 'label' => 'Items', 'settings' => ['models' => [$quote]]]);
    $content->addField($content->newsModel, ['apiKey' => 'sections', 'type' => 'blocks', 'label' => 'Sections', 'settings' => ['models' => [$quote, $columns]]]);
}

it('replaces one text of a long value, byte for byte, and keeps the rest as it was', function (): void {
    $content = ContentFixture::create();
    $body = "# Guide\n\nCroon" . PATCH_SPACES . " installs on PHP hosting.\n\nIt reads `C:\\path` as it is.";
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'body' => $body, 'price' => 10], publish: false);

    $patched = patchRecord($content, $id, [['field' => 'body', 'find' => 'installs on PHP hosting', 'replace' => 'runs on shared hosting']]);

    expect($patched->getStatusCode())->toBe(200, (string) $patched->getContent())
        ->and(json($patched, 'record.draft.body'))->toBe("# Guide\n\nCroon" . PATCH_SPACES . " runs on shared hosting.\n\nIt reads `C:\\path` as it is.")
        ->and(json($patched, 'record.draft.title'))->toBe(['ca' => 'Hola', 'en' => 'Hello'])
        ->and(json($patched, 'record.draft.price'))->toBe(10)
        ->and(json($patched, 'editors.updatedBy.type'))->toBe('user');

    // Text around special characters is found as stored, and edits apply in order.
    $again = patchRecord($content, $id, [
        ['field' => 'body', 'find' => "Croon\u{00A0}…", 'replace' => "Croon\u{00A0}—"],
        ['field' => 'body', 'find' => '—', 'replace' => '–'],
        ['field' => 'title', 'locale' => 'ca', 'find' => 'Hola', 'replace' => 'Bon dia'],
    ]);

    expect(json($again, 'record.draft.body'))->toStartWith("# Guide\n\nCroon\u{00A0}–\u{202F}» runs")
        ->and(json($again, 'record.draft.title'))->toBe(['ca' => 'Bon dia', 'en' => 'Hello'])
        ->and(json($again, 'record.status'))->toBe('draft');
});

it('refuses an edit that matches no text or several, and saves nothing then', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'body' => 'one two two', 'price' => 10], publish: false, locales: ['ca', 'en']);
    $errors = static fn(array $edits): mixed => json(patchRecord($content, $id, array_values($edits)), 'errors');

    expect($errors([
        ['field' => 'body', 'find' => 'one', 'replace' => '1'],
        ['field' => 'body', 'find' => 'three', 'replace' => '3'],
        ['field' => 'body', 'find' => 'two', 'replace' => '2'],
    ]))->toBe(['edits.1.find' => 'not_found', 'edits.2.find' => 'ambiguous'])
        ->and(patchedDraft($content, $id)['body'])->toBe('one two two')
        ->and($errors([
            ['field' => 'colour', 'find' => 'a', 'replace' => 'b'],
            ['field' => 'title', 'find' => 'Hola', 'replace' => 'b'],
            ['field' => 'body', 'locale' => 'en', 'find' => 'one', 'replace' => 'b'],
            ['field' => 'title', 'locale' => 'es', 'find' => 'Hola', 'replace' => 'b'],
            ['field' => 'price', 'find' => '10', 'replace' => '11'],
            ['field' => 'tags', 'find' => 'red', 'replace' => 'blue'],
            ['field' => 'body.0', 'find' => 'one', 'replace' => 'b'],
        ]))->toBe([
            'edits.0.field' => 'unknown',
            'edits.1.locale' => 'required',
            'edits.2.locale' => 'invalid',
            'edits.3.locale' => 'unknown_locale',
            'edits.4.field' => 'not_text',
            'edits.5.field' => 'not_found',
            'edits.6.field' => 'not_found',
        ])
        ->and(json(operation($content->paths, $content->session, 'records.patch', ['id' => $id]), 'errors'))->toBe(['edits' => 'required'])
        ->and($errors([]))->toBe(['edits' => 'invalid'])
        ->and($errors(array_fill(0, 101, ['field' => 'body', 'find' => 'one', 'replace' => '1'])))->toBe(['edits' => 'too_many'])
        ->and($errors([['field' => 'body..x', 'find' => '', 'replace' => 3, 'locale' => 'EN!'], 'body']))->toBe([
            'edits.0.field' => 'invalid',
            'edits.0.locale' => 'invalid',
            'edits.0.find' => 'required',
            'edits.0.replace' => 'invalid',
            'edits.1' => 'invalid',
        ]);
});

it('checks the value it makes as records.update checks it', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'slug', 'type' => 'text', 'label' => 'Slug', 'validations' => ['length' => ['max' => 10]]]);
    $id = $content->record($content->newsModel, ['title' => ['en' => 'Hello'], 'slug' => 'short'], publish: false);

    $long = patchRecord($content, $id, [['field' => 'slug', 'find' => 'short', 'replace' => 'much too long']]);

    expect($long->getStatusCode())->toBe(422)
        ->and(json($long, 'errors'))->toBe(['slug' => 'too_long'])
        ->and(patchedDraft($content, $id)['slug'])->toBe('short');
});

it('edits texts inside blocks and leaves the other blocks as they were', function (): void {
    $content = ContentFixture::create();
    patchBlocks($content);
    $id = $content->record($content->newsModel, ['title' => ['en' => 'Hello'], 'sections' => [
        ['type' => 'quote', 'values' => ['text' => 'First' . PATCH_SPACES, 'author' => 'Ada']],
        ['type' => 'columns', 'values' => ['items' => [
            ['type' => 'quote', 'values' => ['text' => 'Inner quote', 'author' => 'Grace']],
        ]]],
    ]], publish: false);
    $before = patchedDraft($content, $id)['sections'];

    $patched = patchRecord($content, $id, [
        ['field' => 'sections.1.items.0.text', 'find' => 'Inner', 'replace' => 'Nested'],
        ['field' => 'sections.0.author', 'find' => 'Ada', 'replace' => 'Ada Lovelace'],
    ], ['response' => 'summary']);
    $read = operation($content->paths, $content->session, 'records.get', ['id' => $id]);
    $after = json($read, 'record.draft.sections');

    expect($patched->getStatusCode())->toBe(200, (string) $patched->getContent())
        ->and(json($patched, 'changed'))->toBe(['sections'])
        ->and(is_array($before) && is_array($after))->toBeTrue()
        ->and(json($read, 'record.draft.sections.0.values'))->toBe(['text' => 'First' . PATCH_SPACES, 'author' => 'Ada Lovelace'])
        ->and(json($read, 'record.draft.sections.1.values.items.0.values.text'))->toBe('Nested quote')
        // Blocks keep their IDs.
        ->and(array_column(is_array($after) ? $after : [], 'id'))->toBe(array_column(is_array($before) ? $before : [], 'id'))
        ->and(json(patchRecord($content, $id, [['field' => 'sections.2.text', 'find' => 'a', 'replace' => 'b']]), 'errors'))->toBe(['edits.0.field' => 'not_found'])
        ->and(json(patchRecord($content, $id, [['field' => 'sections.0.missing', 'find' => 'a', 'replace' => 'b']]), 'errors'))->toBe(['edits.0.field' => 'not_found']);
});

it('publishes when asked, answers a summary, and logs the edits', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'body' => 'Draft text'], publish: false);

    $published = patchRecord($content, $id, [['field' => 'title', 'locale' => 'en', 'find' => 'Hello', 'replace' => 'Hi']], ['publish' => true, 'response' => 'summary']);
    $record = json($published, 'record');

    expect($published->getStatusCode())->toBe(200)
        ->and(is_array($record) ? array_keys($record) : null)->toBe(['id', 'model', 'status', 'locales', 'publishedLocales', 'meta', 'sample'])
        ->and(json($published, 'record.status'))->toBe('published')
        ->and(json($published, 'changed'))->toBe(['title.en'])
        ->and(json($published, 'editors'))->toBeNull()
        ->and(json(patchRecord($content, $id, [['field' => 'body', 'find' => 'Draft', 'replace' => 'x']], ['response' => 'all']), 'errors'))->toBe(['response' => 'invalid']);

    $entries = json(operation($content->paths, $content->session, 'operations.list'), 'entries');
    $patches = array_values(array_filter(is_array($entries) ? $entries : [], static fn(mixed $entry): bool => is_array($entry) && $entry['operation'] === 'records.patch'));

    expect($patches[1] ?? null)->toMatchArray([
        'outcome' => 'succeeded',
        'input' => ['id' => $id, 'edits' => [['field' => 'title', 'locale' => 'en', 'find' => 'Hello', 'replace' => 'Hi']], 'publish' => true, 'response' => 'summary'],
    ])
        ->and($patches[0]['outcome'] ?? null)->toBe('rejected');
});

it('keeps an actor to the languages and models of their role', function (): void {
    $content = ContentFixture::create();
    testPackages([new RoleLanguagesPackage()]);
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']], publish: false);
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', [
        'name' => 'Translators',
        'permissions' => ['content.manage'],
        'scope' => ['models' => [['modelId' => $content->newsModel, 'actions' => ['edit']]], 'locales' => ['en']],
    ]), 'role.id');
    $token = jsonText(operation($content->paths, $content->session, 'tokens.create', ['name' => 'Translator', 'role' => $role]), 'secret');
    $reader = jsonText(operation($content->paths, $content->session, 'tokens.create', ['name' => 'Reader', 'role' => 'developer', 'readOnly' => true]), 'secret');

    $catalan = patchRecord($content, $id, [['field' => 'title', 'locale' => 'ca', 'find' => 'Hola', 'replace' => 'Adéu']], credentials: $token);
    $english = patchRecord($content, $id, [['field' => 'title', 'locale' => 'en', 'find' => 'Hello', 'replace' => 'Bye']], credentials: $token);
    $publishing = patchRecord($content, $id, [['field' => 'title', 'locale' => 'en', 'find' => 'Bye', 'replace' => 'Hi']], ['publish' => true], $token);
    $readOnly = patchRecord($content, $id, [['field' => 'title', 'locale' => 'en', 'find' => 'Bye', 'replace' => 'Hi']], credentials: $reader);

    expect(json($catalan, 'errors'))->toBe(['title.ca' => 'forbidden'])
        ->and(json($english, 'record.draft.title'))->toBe(['ca' => 'Hola', 'en' => 'Bye'])
        ->and(json($publishing, 'reason'))->toBe('forbidden')
        ->and(json($readOnly, 'reason'))->toBe('read_only')
        ->and(patchedDraft($content, $id)['title'])->toBe(['ca' => 'Hola', 'en' => 'Bye']);
});

it('reaches a block field named values, translated block fields, and several languages of one field', function (): void {
    $content = ContentFixture::create();
    $item = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'item', 'kind' => 'block', 'label' => 'Item']), 'model.id');
    $row = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'row', 'kind' => 'block', 'label' => 'Row']), 'model.id');
    assert(is_string($item) && is_string($row));
    $content->addField($item, ['apiKey' => 'text', 'type' => 'text', 'label' => 'Text']);
    $content->addField($row, ['apiKey' => 'label', 'type' => 'text', 'label' => 'Label']);
    // `values` may name a field of a block: only `type` is reserved.
    $content->addField($row, ['apiKey' => 'values', 'type' => 'blocks', 'label' => 'Values', 'settings' => ['models' => [$item]]]);
    $content->addField($content->newsModel, ['apiKey' => 'rows', 'type' => 'blocks', 'label' => 'Rows', 'localized' => true, 'settings' => ['models' => [$row]]]);
    $rows = static fn(string $text): array => [['type' => 'row', 'values' => ['label' => 'Price', 'values' => [['type' => 'item', 'values' => ['text' => $text]]]]]];
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'rows' => ['ca' => $rows('Gratuït'), 'en' => $rows('Free')]], publish: false);

    $patched = patchRecord($content, $id, [
        ['field' => 'rows.0.values.0.text', 'locale' => 'ca', 'find' => 'Gratuït', 'replace' => 'De franc'],
        ['field' => 'rows.0.values.0.text', 'locale' => 'en', 'find' => 'Free', 'replace' => 'Free of charge'],
        ['field' => 'title', 'locale' => 'ca', 'find' => 'Hola', 'replace' => 'Bon dia'],
        ['field' => 'title', 'locale' => 'en', 'find' => 'Hello', 'replace' => 'Good morning'],
    ], ['response' => 'summary']);
    $read = operation($content->paths, $content->session, 'records.get', ['id' => $id]);

    expect($patched->getStatusCode())->toBe(200, (string) $patched->getContent())
        ->and(json($patched, 'changed'))->toBe(['title.ca', 'title.en', 'rows.ca', 'rows.en'])
        ->and(json($read, 'record.draft.rows.ca.0.values.values.0.values.text'))->toBe('De franc')
        ->and(json($read, 'record.draft.rows.en.0.values.values.0.values.text'))->toBe('Free of charge')
        ->and(json($read, 'record.draft.title'))->toBe(['ca' => 'Bon dia', 'en' => 'Good morning'])
        // A block's ID and model are not text to edit.
        ->and(json(patchRecord($content, $id, [['field' => 'rows.0.type', 'locale' => 'en', 'find' => 'm_', 'replace' => 'x']]), 'errors'))->toBe(['edits.0.field' => 'not_found'])
        ->and(json(patchRecord($content, $id, [['field' => 'rows.0.id', 'locale' => 'en', 'find' => '-', 'replace' => 'x']]), 'errors'))->toBe(['edits.0.field' => 'not_found']);
});
