<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Extension\LoadedPackage;
use Croon\Tests\Support\BannerType;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\LockedFieldPackage;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\RoleLanguagesPackage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The fixture's content with three block models: `hero` (a required
 * heading, an image, and a link to a category), `quote` (a text and a
 * required author), and `columns` (blocks of quotes). News get `sections`,
 * modular content of all three.
 *
 * @return array{0: ContentFixture, 1: array<string, string>}
 */
function blockContent(): array
{
    $content = ContentFixture::create();
    $ids = [
        'hero' => blockModel($content, 'hero', 'Hero'),
        'quote' => blockModel($content, 'quote', 'Quote'),
        'columns' => blockModel($content, 'columns', 'Columns'),
    ];
    $content->addField($ids['hero'], ['apiKey' => 'heading', 'type' => 'text', 'label' => 'Heading', 'required' => true]);
    $content->addField($ids['hero'], ['apiKey' => 'image', 'type' => 'media', 'label' => 'Image']);
    $content->addField($ids['hero'], ['apiKey' => 'link', 'type' => 'relation', 'label' => 'Link', 'settings' => ['models' => [$content->categoryModel]]]);
    $content->addField($ids['quote'], ['apiKey' => 'text', 'type' => 'longText', 'label' => 'Text']);
    $content->addField($ids['quote'], ['apiKey' => 'author', 'type' => 'text', 'label' => 'Author', 'required' => true]);
    $content->addField($ids['columns'], ['apiKey' => 'items', 'type' => 'blocks', 'label' => 'Items', 'settings' => ['models' => [$ids['quote']]]]);
    $ids['sections'] = $content->addField($content->newsModel, ['apiKey' => 'sections', 'type' => 'blocks', 'label' => 'Sections', 'settings' => ['models' => [$ids['hero'], $ids['quote'], $ids['columns']]]]);

    return [$content, $ids];
}

function blockModel(ContentFixture $content, string $apiKey, string $label): string
{
    $id = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => $apiKey, 'kind' => 'block', 'label' => $label]), 'model.id');

    return is_string($id) ? $id : throw new LogicException('No block model.');
}

/**
 * The errors of adding a field, or null when it is added.
 *
 * @param  array<mixed>  $field
 */
function newFieldErrors(ContentFixture $content, string $modelId, array $field): mixed
{
    return json(operation($content->paths, $content->session, 'fields.create', array_merge(['modelId' => $modelId, 'label' => 'Field'], array_filter($field, is_string(...), ARRAY_FILTER_USE_KEY))), 'errors');
}

/**
 * @param  array<string, mixed>  $values
 */
function saveNews(ContentFixture $content, array $values): Response
{
    return operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Hola', 'en' => 'Hello']] + $values]);
}

it('accepts only block models in block fields and keeps their fields simple', function (): void {
    [$content, $ids] = blockContent();
    $field = static fn(string $modelId, array $field): mixed => newFieldErrors($content, $modelId, $field);

    expect($field($content->newsModel, ['apiKey' => 'wrong', 'type' => 'blocks', 'settings' => ['models' => [$content->categoryModel]]]))->toBe(['settings' => 'invalid_reference'])
        ->and($field($content->newsModel, ['apiKey' => 'none', 'type' => 'blocks']))->toBe(['settings.models' => 'required'])
        ->and($field($content->newsModel, ['apiKey' => 'few', 'type' => 'blocks', 'settings' => ['models' => [$ids['quote']], 'min' => 3, 'max' => 2]]))->toBe(['settings.max' => 'invalid'])
        ->and($field($ids['quote'], ['apiKey' => 'translated', 'type' => 'text', 'localized' => true]))->toBe(['localized' => 'unsupported'])
        ->and($field($ids['quote'], ['apiKey' => 'code', 'type' => 'text', 'validations' => ['unique' => true]]))->toBe(['validations.unique' => 'unsupported'])
        ->and($field($ids['quote'], ['apiKey' => 'type', 'type' => 'text']))->toBe(['apiKey' => 'reserved'])
        ->and($field($content->newsModel, ['apiKey' => 'type', 'type' => 'text']))->toBeNull();
});

it('refuses blocks that nest in themselves or deeper than three levels', function (): void {
    [$content, $ids] = blockContent();
    $field = static fn(string $modelId, string $apiKey, array $models): mixed => json(operation($content->paths, $content->session, 'fields.create', ['modelId' => $modelId, 'apiKey' => $apiKey, 'type' => 'blocks', 'label' => 'Nested', 'settings' => ['models' => $models]]), 'errors');
    $row = blockModel($content, 'row', 'Row');
    $page = blockModel($content, 'page', 'Page');

    $loop = ['settings' => 'too_deep', 'models.columns.fields.items.settings' => 'too_deep'];

    // quote (1) < columns (2) < row (3): still allowed; page would be a fourth level.
    expect($field($ids['quote'], 'again', [$ids['quote']]))->toEqual($loop)
        ->and($field($ids['quote'], 'back', [$ids['columns']]))->toEqual($loop)
        ->and($field($row, 'columns', [$ids['columns']]))->toBeNull()
        ->and($field($page, 'rows', [$row]))->toBe(['settings' => 'too_deep'])
        // A block deep inside others makes the outer ones too deep: both are named.
        ->and($field($ids['quote'], 'inner', [blockModel($content, 'leaf', 'Leaf')]))->toEqual([
            'settings' => 'too_deep',
            'models.row.fields.columns.settings' => 'too_deep',
        ]);
});

it('refuses to delete a block model that a field holds', function (): void {
    [$content, $ids] = blockContent();
    $unused = blockModel($content, 'unused', 'Unused');

    expect(json(operation($content->paths, $content->session, 'models.delete', ['id' => $ids['quote']]), 'errors'))->toBe(['id' => 'in_use'])
        ->and(operation($content->paths, $content->session, 'models.delete', ['id' => $unused])->getStatusCode())->toBe(200);
});

it('stores blocks keyed by field ID and returns them keyed by API name', function (): void {
    [$content, $ids] = blockContent();
    $saved = saveNews($content, ['sections' => [
        ['type' => $ids['hero'], 'values' => ['heading' => 'Welcome']],
        ['id' => '019a8b7c-0000-7000-8000-000000000001', 'type' => $ids['columns'], 'values' => ['items' => [['type' => $ids['quote'], 'values' => ['author' => 'Ada']]]]],
    ]]);
    $sections = (array) json($saved, 'record.draft.sections');

    expect($saved->getStatusCode())->toBe(200)
        ->and($sections)->toHaveCount(2)
        ->and(json($saved, 'record.draft.sections.0.type'))->toBe($ids['hero'])
        ->and(json($saved, 'record.draft.sections.0.id'))->toMatch('/^[0-9a-f]{8}-/')
        ->and(json($saved, 'record.draft.sections.0.values'))->toBe(['heading' => 'Welcome'])
        ->and(json($saved, 'record.draft.sections.1.id'))->toBe('019a8b7c-0000-7000-8000-000000000001')
        ->and(json($saved, 'record.draft.sections.1.values.items.0.values'))->toBe(['author' => 'Ada']);

    $row = (new Container($content->paths))->records()->find(jsonText($saved, 'record.id'));
    $sections = $row?->draft[$ids['sections']] ?? null;
    $hero = is_array($sections) ? $sections[0] ?? null : null;

    expect(is_array($hero) ? array_keys(is_array($hero['values']) ? $hero['values'] : []) : null)->toHaveCount(1)
        ->and(is_array($hero) && is_array($hero['values']) ? array_key_first($hero['values']) : null)->toStartWith('f_');
});

it('checks the values inside blocks as a record’s values, keyed by their place', function (): void {
    [$content, $ids] = blockContent();

    expect(json(saveNews($content, ['sections' => [
        ['type' => $ids['quote'], 'values' => ['author' => ['not text']]],
        ['type' => $ids['hero'], 'values' => ['nope' => 'x']],
        ['type' => $ids['columns'], 'values' => ['items' => [['type' => $ids['quote'], 'values' => ['text' => 5]]]]],
    ]]), 'errors'))->toBe([
        'sections.0.author' => 'invalid',
        'sections.1.nope' => 'unknown',
        'sections.2.items.0.text' => 'invalid',
    ])
        ->and(json(saveNews($content, ['sections' => [['type' => $ids['quote'], 'values' => ['author' => 'Ada']], ['type' => $content->categoryModel]]]), 'errors'))->toBe(['sections.1' => 'block_not_allowed'])
        ->and(json(saveNews($content, ['sections' => [['id' => '019a8b7c-0000-7000-8000-000000000001', 'type' => $ids['quote']], ['id' => '019a8b7c-0000-7000-8000-000000000001', 'type' => $ids['quote']]]]), 'errors'))->toBe(['sections' => 'duplicate_block'])
        ->and(json(saveNews($content, ['sections' => [['type' => $ids['quote'], 'values' => ['text' => str_repeat('a', 1_000_001)]]]]), 'errors'))->toBe(['sections' => 'too_long'])
        ->and(json(saveNews($content, ['sections' => [['type' => $ids['quote'], 'colour' => 'red']]]), 'errors'))->toBe(['sections' => 'invalid'])
        ->and(json(saveNews($content, ['sections' => [['id' => 'a', 'type' => $ids['quote']]]]), 'errors'))->toBe(['sections' => 'invalid']);
});

it('bounds how many blocks a field holds', function (): void {
    [$content, $ids] = blockContent();
    $content->addField($content->newsModel, ['apiKey' => 'pair', 'type' => 'blocks', 'label' => 'Pair', 'settings' => ['models' => [$ids['quote']], 'min' => 2, 'max' => 2]]);
    $quote = ['type' => $ids['quote'], 'values' => ['author' => 'Ada']];

    expect(json(saveNews($content, ['pair' => [$quote]]), 'errors'))->toBe(['pair' => 'too_few'])
        ->and(json(saveNews($content, ['pair' => [$quote, $quote, $quote]]), 'errors'))->toBe(['pair' => 'too_many'])
        ->and(saveNews($content, ['pair' => [$quote, $quote]])->getStatusCode())->toBe(200)
        ->and(saveNews($content, ['pair' => []])->getStatusCode())->toBe(200);
});

it('accepts a single block as the object sites read or as a list of one', function (): void {
    [$content, $ids] = blockContent();
    $lead = $content->addField($content->newsModel, ['apiKey' => 'lead', 'type' => 'blocks', 'label' => 'Lead', 'settings' => ['models' => [$ids['quote']], 'single' => true]]);
    $quote = static fn(string $id): array => ['id' => $id, 'type' => $ids['quote'], 'values' => ['author' => 'Ada']];
    $asObject = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'lead' => $quote('019a8b7c-0000-7000-8000-000000000001')]);
    $asList = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'lead' => [$quote('019a8b7c-0000-7000-8000-000000000001')]]);
    $records = (new Container($content->paths))->records();
    $token = $content->contentToken();

    expect($records->find($asObject)?->draft[$lead] ?? null)->toHaveCount(1)
        ->and($records->find($asObject)?->draft[$lead] ?? null)->toBe($records->find($asList)?->draft[$lead] ?? null)
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $asObject]), 'record.draft.lead'))->toBe([$quote('019a8b7c-0000-7000-8000-000000000001')])
        ->and(json($content->get("/api/content/news/{$asObject}", $token), 'data.lead'))->toBe(json($content->get("/api/content/news/{$asList}", $token), 'data.lead'))
        ->and(json($content->get("/api/content/news/{$asObject}", $token), 'data.lead'))->toBe(['id' => '019a8b7c-0000-7000-8000-000000000001', 'type' => 'quote', 'text' => null, 'author' => 'Ada'])
        ->and(json(saveNews($content, ['lead' => [$quote('019a8b7c-0000-7000-8000-000000000001'), $quote('019a8b7c-0000-7000-8000-000000000002')]]), 'errors'))->toBe(['lead' => 'too_many'])
        ->and(json(saveNews($content, ['lead' => ['type' => $ids['quote'], 'colour' => 'red']]), 'errors'))->toBe(['lead' => 'invalid'])
        ->and(json(saveNews($content, ['lead' => null]), 'record.draft.lead'))->toBeNull()
        // Only a single block field takes one block without a list.
        ->and(json(saveNews($content, ['sections' => $quote('019a8b7c-0000-7000-8000-000000000003')]), 'errors'))->toBe(['sections' => 'invalid']);
});

it('accepts a block model by API name, as sites read it, and stores its ID', function (): void {
    [$content, $ids] = blockContent();
    $byId = saveNews($content, ['sections' => [
        ['id' => '019a8b7c-0000-7000-8000-000000000001', 'type' => $ids['columns'], 'values' => ['items' => [['id' => '019a8b7c-0000-7000-8000-000000000002', 'type' => $ids['quote'], 'values' => ['author' => 'Ada']]]]],
    ]]);
    $byName = saveNews($content, ['sections' => [
        ['id' => '019a8b7c-0000-7000-8000-000000000001', 'type' => 'columns', 'values' => ['items' => [['id' => '019a8b7c-0000-7000-8000-000000000002', 'type' => 'quote', 'values' => ['author' => 'Ada']]]]],
    ]]);
    $stored = static fn(Response $saved): mixed => (new Container($content->paths))->records()->find(jsonText($saved, 'record.id'))?->draft;

    expect($byName->getStatusCode())->toBe(200)
        ->and(json($byName, 'record.draft.sections'))->toBe(json($byId, 'record.draft.sections'))
        ->and(json($byName, 'record.draft.sections.0.values.items.0.type'))->toBe($ids['quote'])
        ->and($stored($byName))->toBe($stored($byId));
});

it('refuses a block model API name the field does not hold, as it refuses its ID', function (): void {
    [$content, $ids] = blockContent();

    expect(json(saveNews($content, ['sections' => [['type' => 'quote', 'values' => ['author' => 'Ada']], ['type' => 'missing']]]), 'errors'))->toBe(['sections.1' => 'block_not_allowed'])
        ->and(json(saveNews($content, ['sections' => [['type' => 'columns', 'values' => ['items' => [['type' => 'hero', 'values' => []]]]]]]), 'errors'))->toBe(['sections.0.items.0' => 'block_not_allowed'])
        ->and(json(saveNews($content, ['sections' => [['type' => 'columns', 'values' => ['items' => [['type' => $ids['hero'], 'values' => []]]]]]]), 'errors'))->toBe(['sections.0.items.0' => 'block_not_allowed'])
        ->and(json(saveNews($content, ['sections' => [['type' => 'Not a name']]]), 'errors'))->toBe(['sections' => 'invalid']);
});

it('writes back the blocks of a record as they are read', function (): void {
    [$content, $ids] = blockContent();
    $content->addField($content->newsModel, ['apiKey' => 'lead', 'type' => 'blocks', 'label' => 'Lead', 'settings' => ['models' => [$ids['quote']], 'single' => true]]);
    $news = jsonText(saveNews($content, [
        'lead' => ['type' => 'quote', 'values' => ['author' => 'Ada']],
        'sections' => [
            ['type' => $ids['hero'], 'values' => ['heading' => 'Hi']],
            ['type' => 'columns', 'values' => ['items' => [['type' => 'quote', 'values' => ['author' => 'Grace', 'text' => 'Words']]]]],
        ],
    ]), 'record.id');
    $stored = static fn(): mixed => (new Container($content->paths))->records()->find($news)?->draft;
    $before = $stored();
    $read = (array) json(operation($content->paths, $content->session, 'records.get', ['id' => $news]), 'record.draft');
    $written = operation($content->paths, $content->session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => $read]);

    expect($before)->not->toBeNull()
        ->and($written->getStatusCode())->toBe(200)
        ->and(json($written, 'record.draft'))->toBe($read)
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $news]), 'record.draft'))->toBe($read)
        ->and($stored())->toBe($before);

    // A single block and block types as sites read them write back too.
    operation($content->paths, $content->session, 'records.publish', ['id' => $news]);
    $site = $content->get("/api/content/news/{$news}", $content->contentToken());
    $lead = (array) json($site, 'data.lead');
    $rewritten = operation($content->paths, $content->session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => [
        'lead' => ['id' => $lead['id'] ?? null, 'type' => $lead['type'] ?? null, 'values' => array_diff_key($lead, ['id' => true, 'type' => true])],
    ]]);

    expect(json($rewritten, 'record.draft'))->toBe($read)
        ->and($stored())->toBe($before);
});

it('gives the blocks of a duplicated record IDs of their own, at any depth', function (): void {
    [$content, $ids] = blockContent();
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    $news = jsonText(saveNews($content, ['sections' => [
        ['type' => 'hero', 'values' => ['heading' => 'Hi', 'link' => $category]],
        ['type' => 'columns', 'values' => ['items' => [['type' => 'quote', 'values' => ['author' => 'Grace']]]]],
    ]]), 'record.id');
    /** @return list<string> */
    $blockIds = static function (mixed $sections): array {
        preg_match_all('/"id":"([^"]+)"/', json_encode($sections, JSON_THROW_ON_ERROR), $found);

        return $found[1];
    };
    $withoutIds = static function (mixed $sections) use (&$withoutIds): mixed {
        return is_array($sections) ? array_map($withoutIds, array_diff_key($sections, ['id' => true])) : $sections;
    };

    $original = json(operation($content->paths, $content->session, 'records.get', ['id' => $news]), 'record.draft.sections');
    $copy = json(operation($content->paths, $content->session, 'records.duplicate', ['id' => $news]), 'record.draft.sections');

    expect($blockIds($copy))->toHaveCount(3)
        ->and(array_intersect($blockIds($copy), $blockIds($original)))->toBe([])
        ->and($withoutIds($copy))->toBe($withoutIds($original));
});

it('asks the record write rules about the fields inside blocks, at any depth', function (): void {
    testPackages([new LockedFieldPackage('author')]);
    [$content, $ids] = blockContent();
    $news = jsonText(saveNews($content, ['sections' => [['type' => 'columns', 'values' => ['items' => []]]]]), 'record.id');
    $blockId = static fn(string $path): string => jsonText(operation($content->paths, $content->session, 'records.get', ['id' => $news]), "record.draft.sections.{$path}");
    $update = static fn(array $sections): mixed => json(operation($content->paths, $content->session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['sections' => $sections]]), 'errors');
    $columns = $blockId('0.id');
    $withQuote = static fn(array $quote): array => [['id' => $columns, 'type' => 'columns', 'values' => ['items' => [$quote]]]];

    // Adding a block with a value of the locked field changes it; adding one without does not.
    expect($update($withQuote(['type' => 'quote', 'values' => ['author' => 'Ada']])))->toBe(['sections' => 'forbidden'])
        ->and($update($withQuote(['type' => 'quote', 'values' => ['text' => 'Words']])))->toBeNull();

    $quote = $blockId('0.values.items.0.id');

    expect($update($withQuote(['id' => $quote, 'type' => 'quote', 'values' => ['text' => 'Other words']])))->toBeNull()
        ->and($update($withQuote(['id' => $quote, 'type' => 'quote', 'values' => ['text' => 'Other words', 'author' => 'Grace']])))->toBe(['sections' => 'forbidden']);
});

it('asks for required values inside blocks when publishing, in each language of a translated field', function (): void {
    [$content, $ids] = blockContent();
    $content->addField($content->categoryModel, ['apiKey' => 'parts', 'type' => 'blocks', 'label' => 'Parts', 'localized' => true, 'settings' => ['models' => [$ids['quote']]]]);
    $news = jsonText(saveNews($content, ['sections' => [
        ['type' => $ids['hero'], 'values' => []],
        ['type' => $ids['columns'], 'values' => ['items' => [['type' => $ids['quote'], 'values' => ['text' => 'Hi']]]]],
    ]]), 'record.id');
    $category = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => [
        'name' => 'Travel',
        'parts' => ['ca' => [['type' => $ids['quote'], 'values' => ['author' => 'Ada']]], 'en' => [['type' => $ids['quote'], 'values' => []]]],
    ]]);

    expect(json(operation($content->paths, $content->session, 'records.publish', ['id' => $news]), 'errors'))->toBe([
        'sections.0.heading' => 'required',
        'sections.1.items.0.author' => 'required',
    ])
        ->and(json(operation($content->paths, $content->session, 'records.publish', ['id' => jsonText($category, 'record.id')]), 'errors'))->toBe(['parts.en.0.author' => 'required']);
});

it('checks records and assets linked inside blocks, and finds them as links and usage', function (): void {
    [$content, $ids] = blockContent();
    $category = $content->record($content->categoryModel, ['name' => 'Travel']);
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $pdf = MediaFiles::asset($content->paths, $content->session, 'guide.pdf', "%PDF-1.4\n%%EOF\n");
    $news = $content->record($content->newsModel, [
        'title' => ['ca' => 'Hola', 'en' => 'Hello'],
        'sections' => [['type' => $ids['hero'], 'values' => ['heading' => 'Hi', 'link' => $category, 'image' => $photo]]],
    ]);
    $links = operation($content->paths, $content->session, 'records.links', ['id' => $category]);
    $usage = operation($content->paths, $content->session, 'assets.usage', ['id' => $photo]);

    expect(json(saveNews($content, ['sections' => [['type' => $ids['hero'], 'values' => ['heading' => 'Hi', 'link' => $news]]]]), 'errors'))->toBe(['sections.0.link' => 'invalid_reference'])
        ->and(json(saveNews($content, ['sections' => [['type' => $ids['hero'], 'values' => ['heading' => 'Hi', 'image' => $pdf]]]]), 'errors'))->toBe(['sections.0.image' => 'kind_not_allowed'])
        ->and(json($links, 'total'))->toBe(1)
        ->and(json($links, 'links.0.record.id'))->toBe($news)
        ->and(json($usage, 'total'))->toBe(1)
        ->and(json($usage, 'links.0.record.id'))->toBe($news)
        ->and(json(operation($content->paths, $content->session, 'assets.delete', ['id' => $photo]), 'reason'))->toBe('in_use');
});

it('serves blocks by API name with assets resolved and relations included on request', function (): void {
    [$content, $ids] = blockContent();
    $category = $content->record($content->categoryModel, ['name' => 'Travel']);
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $news = $content->record($content->newsModel, [
        'title' => ['ca' => 'Hola', 'en' => 'Hello'],
        'sections' => [
            ['type' => $ids['hero'], 'values' => ['heading' => 'Hi', 'link' => $category, 'image' => $photo]],
            ['type' => $ids['columns'], 'values' => ['items' => [['type' => $ids['quote'], 'values' => ['author' => 'Ada', 'text' => 'Words']]]]],
        ],
    ]);
    $token = $content->contentToken();
    $plain = $content->get("/api/content/news/{$news}", $token);
    $included = $content->get("/api/content/news/{$news}?include=sections", $token);

    expect(json($plain, 'data.sections.0'))->toMatchArray(['type' => 'hero', 'heading' => 'Hi', 'link' => $category])
        ->and(array_keys((array) json($plain, 'data.sections.0')))->toBe(['id', 'type', 'heading', 'image', 'link'])
        ->and(json($plain, 'data.sections.0.image.id'))->toBe($photo)
        ->and(json($plain, 'data.sections.0.image.kind'))->toBe('image')
        ->and(json($plain, 'data.sections.1.type'))->toBe('columns')
        ->and(json($plain, 'data.sections.1.items.0'))->toMatchArray(['type' => 'quote', 'text' => 'Words', 'author' => 'Ada'])
        ->and(json($included, 'data.sections.0.link.id'))->toBe($category)
        ->and(json($included, 'data.sections.0.link.name'))->toBe('Travel')
        ->and(json($content->get("/api/content/news?filter[sections]={$category}", $token), 'errors'))->toBe(['filter.sections' => 'invalid']);
});

it('serves the link, the assets, and the blocks of a type that has them all', function (): void {
    [$content, $ids] = blockContent();
    testPackages([new LoadedPackage('acme', new BannerType())]);
    $content->addField($content->categoryModel, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug']);
    $content->addField($content->newsModel, ['apiKey' => 'banner', 'type' => 'acme.banner', 'label' => 'Banner', 'settings' => ['records' => [$content->categoryModel], 'blocks' => [$ids['hero']], 'itemsKey' => 'parts']]);
    $travel = $content->record($content->categoryModel, ['name' => 'Travel', 'slug' => 'travel']);
    $linked = $content->record($content->categoryModel, ['name' => 'Food', 'slug' => 'food']);
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $news = $content->record($content->newsModel, [
        'title' => ['ca' => 'Hola', 'en' => 'Hello'],
        'banner' => ['record' => $travel, 'image' => $photo, 'parts' => [['type' => $ids['hero'], 'values' => ['heading' => 'Hi', 'link' => $linked]]]],
    ]);
    $token = $content->contentToken();
    $plain = $content->get("/api/content/news/{$news}", $token);
    $included = $content->get("/api/content/news/{$news}?include=banner", $token);

    expect(json($plain, 'data.banner.record'))->toBe('travel')
        ->and(json($plain, 'data.banner.image.id'))->toBe($photo)
        ->and(json($plain, 'data.banner.parts.0'))->toMatchArray(['type' => 'hero', 'heading' => 'Hi', 'link' => $linked])
        ->and(json($included, 'data.banner.parts.0.link.name'))->toBe('Food')
        ->and(json($included, 'data.banner.record'))->toBe('travel')
        ->and(json(operation($content->paths, $content->session, 'records.links', ['id' => $travel]), 'total'))->toBe(1)
        ->and(json(operation($content->paths, $content->session, 'assets.usage', ['id' => $photo]), 'total'))->toBe(1);
});

it('lets a role edit a translated block field only in its languages', function (): void {
    [$content, $ids] = blockContent();
    // Limiting a role's languages needs a check of them, which Pro registers.
    testPackages([new RoleLanguagesPackage()]);
    $content->addField($content->categoryModel, ['apiKey' => 'parts', 'type' => 'blocks', 'label' => 'Parts', 'localized' => true, 'settings' => ['models' => [$ids['quote']]]]);
    $category = $content->record($content->categoryModel, ['name' => 'Travel'], publish: false);
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', [
        'name' => 'English editors',
        'permissions' => ['content.manage'],
        'scope' => ['models' => null, 'locales' => ['en']],
    ]), 'role.id');
    createUser($content->paths, $role, 'grace@example.com');
    $editor = signIn($content->paths, 'grace@example.com');
    $parts = static fn(string $locale): Response => operation($content->paths, $editor, 'records.update', ['id' => $category, 'version' => versionOf($content->paths, $category), 'values' => [
        'parts' => [$locale => [['type' => $ids['quote'], 'values' => ['author' => 'Ada']]]],
    ]]);

    expect(json($parts('ca'), 'errors'))->toBe(['parts.ca' => 'forbidden'])
        ->and($parts('en')->getStatusCode())->toBe(200);
});
