<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs `records.list` on the fixture's news with these extra inputs.
 *
 * @param  array<string, mixed>  $input
 */
function filteredNews(ContentFixture $content, array $input): Response
{
    return operation($content->paths, $content->session, 'records.list', ['modelId' => $content->newsModel] + $input);
}

/**
 * The IDs `records.list` returns for the fixture's news with `$filter`,
 * and the other inputs, in order.
 *
 * @param  array<string, mixed>  $filter
 * @param  array<string, mixed>  $input
 * @return list<mixed>
 */
function filteredIds(ContentFixture $content, array $filter, array $input = []): array
{
    $answer = filteredNews($content, ['filter' => $filter] + $input);

    expect($answer->getStatusCode())->toBe(200, (string) $answer->getContent());

    return array_column((array) json($answer, 'records'), 'id');
}

it('filters the list by status', function (): void {
    $content = ContentFixture::create();
    $draft = $content->record($content->newsModel, ['title' => ['ca' => 'Esborrany']], publish: false);
    $published = $content->record($content->newsModel, ['title' => ['ca' => 'Publicat', 'en' => 'Published']]);
    $changed = $content->record($content->newsModel, ['title' => ['ca' => 'Canviat', 'en' => 'Changed']]);
    operation($content->paths, $content->session, 'records.update', ['id' => $changed, 'version' => versionOf($content->paths, $changed), 'values' => ['price' => 5]]);
    $unpublished = $content->record($content->newsModel, ['title' => ['ca' => 'Retirat', 'en' => 'Withdrawn']]);
    operation($content->paths, $content->session, 'records.unpublish', ['id' => $unpublished]);

    expect(filteredIds($content, ['status' => 'draft']))->toEqualCanonicalizing([$draft, $unpublished])
        ->and(filteredIds($content, ['status' => 'published']))->toBe([$published])
        ->and(filteredIds($content, ['status' => 'changed']))->toBe([$changed])
        ->and(filteredIds($content, ['status' => ['in' => 'published,changed']]))->toEqualCanonicalizing([$published, $changed])
        ->and(json(filteredNews($content, ['filter' => ['status' => 'changed']]), 'total'))->toBe(1);
});

it('filters the list by when records were created and last changed', function (): void {
    $content = ContentFixture::create();
    $connection = (new Container($content->paths))->connection();
    $at = static function (string $created, string $updated) use ($content, $connection): string {
        $id = $content->record($content->newsModel, ['title' => ['ca' => $created]], publish: false);
        $connection->execute('UPDATE ' . $connection->table('records') . ' SET created_at = :created, updated_at = :updated WHERE id = :id', ['created' => $created, 'updated' => $updated, 'id' => $id]);

        return $id;
    };
    $january = $at('2026-01-15 10:00:00', '2026-03-01 08:00:00');
    $february = $at('2026-02-10 23:30:00', '2026-02-11 00:00:00');
    $march = $at('2026-03-20 00:00:00', '2026-03-20 00:00:00');

    expect(filteredIds($content, ['createdAt' => ['lt' => '2026-02-01T00:00:00Z']]))->toBe([$january])
        ->and(filteredIds($content, ['createdAt' => ['gt' => '2026-02-10T23:30:00Z']]))->toBe([$march])
        ->and(filteredIds($content, ['createdAt' => ['gte' => '2026-02-10T23:30:00Z']], ['sort' => 'createdAt']))->toBe([$february, $march])
        ->and(filteredIds($content, ['createdAt' => ['between' => '2026-02-01T00:00:00Z,2026-03-20T00:00:00Z']], ['sort' => 'createdAt']))->toBe([$february, $march])
        ->and(filteredIds($content, ['updatedAt' => ['lte' => '2026-03-01T08:00:00Z']], ['sort' => 'createdAt']))->toBe([$january, $february])
        ->and(filteredIds($content, ['createdAt' => ['gte' => '2026-02-01T00:00:00Z'], 'updatedAt' => ['lt' => '2026-03-01T00:00:00Z']]))->toBe([$february]);
});

it('filters the list by sample content, unless a field has that name', function (): void {
    $content = ContentFixture::create();
    $real = $content->record($content->newsModel, ['title' => ['ca' => 'Real']], publish: false);
    $none = json(filteredNews($content, []), 'hasSamples');
    $sample = jsonText(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Mostra']], 'sample' => true]), 'record.id');

    expect($none)->toBeFalse()
        ->and(filteredIds($content, ['sample' => 'true']))->toBe([$sample])
        ->and(filteredIds($content, ['sample' => ['eq' => 'false']]))->toBe([$real])
        ->and(json(filteredNews($content, ['filter' => ['sample' => 'false']]), 'hasSamples'))->toBeTrue()
        ->and(json(filteredNews($content, ['filter' => ['sample' => 'maybe']]), 'errors'))->toBe(['filter.sample' => 'invalid'])
        ->and(json(filteredNews($content, ['filter' => ['sample' => ['in' => 'true,false']]]), 'errors'))->toBe(['filter.sample' => 'invalid']);

    $content->addField($content->newsModel, ['apiKey' => 'sample', 'type' => 'text', 'label' => 'Sample']);
    $named = $content->record($content->newsModel, ['title' => ['ca' => 'Teixit'], 'sample' => 'Cotton'], publish: false);

    expect(filteredIds($content, ['sample' => 'Cotton']))->toBe([$named]);
});

it('filters text, numbers, booleans, options, and dates with the operators of their type', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'email', 'type' => 'email', 'label' => 'Email']);
    $content->addField($content->newsModel, ['apiKey' => 'state', 'type' => 'select', 'label' => 'State', 'settings' => ['options' => [['value' => 'open', 'label' => 'Open'], ['value' => 'done', 'label' => 'Done'], ['value' => 'late', 'label' => 'Late']]]]);
    $content->addField($content->newsModel, ['apiKey' => 'day', 'type' => 'dateTime', 'label' => 'Day', 'settings' => ['includeTime' => false]]);
    $content->addField($content->newsModel, ['apiKey' => 'starts', 'type' => 'dateTime', 'label' => 'Starts']);
    $a = $content->record($content->newsModel, ['title' => ['ca' => 'École d’été'], 'email' => 'ada@example.com', 'price' => 5, 'featured' => true, 'state' => 'open', 'tags' => ['red'], 'day' => '2026-01-31', 'starts' => '2026-01-31T22:00:00Z'], publish: false);
    $b = $content->record($content->newsModel, ['title' => ['ca' => 'Fira 100%'], 'email' => 'bob@example.org', 'price' => 20, 'featured' => false, 'state' => 'done', 'tags' => ['red', 'blue'], 'day' => '2026-02-01', 'starts' => '2026-02-01T00:00:00Z'], publish: false);
    $c = $content->record($content->newsModel, ['title' => ['ca' => 'Res']], publish: false);
    $sorted = ['sort' => 'price'];

    expect(filteredIds($content, ['title' => 'Res']))->toBe([$c])
        ->and(filteredIds($content, ['title' => ['contains' => 'ECOLE']]))->toBe([$a])
        ->and(filteredIds($content, ['title' => ['contains' => '100%']]))->toBe([$b])
        ->and(filteredIds($content, ['title' => ['contains' => '0%']]))->toBe([$b])
        ->and(filteredIds($content, ['email' => ['contains' => 'example.org']]))->toBe([$b])
        ->and(filteredIds($content, ['email' => ['exists' => 'false']]))->toBe([$c])
        ->and(filteredIds($content, ['email' => ['exists' => 'true']], $sorted))->toBe([$a, $b])
        ->and(filteredIds($content, ['price' => '20']))->toBe([$b])
        ->and(filteredIds($content, ['price' => ['gt' => '5']]))->toBe([$b])
        ->and(filteredIds($content, ['price' => ['lt' => '20']]))->toBe([$a])
        ->and(filteredIds($content, ['price' => ['between' => '5,20']], $sorted))->toBe([$a, $b])
        ->and(filteredIds($content, ['price' => ['between' => '6,19.5']]))->toBe([])
        ->and(filteredIds($content, ['price' => ['exists' => 'false']]))->toBe([$c])
        ->and(filteredIds($content, ['featured' => 'true']))->toBe([$a])
        ->and(filteredIds($content, ['featured' => 'false']))->toBe([$c, $b])
        ->and(filteredIds($content, ['state' => ['in' => 'done,late']]))->toBe([$b])
        ->and(filteredIds($content, ['tags' => ['in' => 'blue']]))->toBe([$b])
        ->and(filteredIds($content, ['tags' => ['in' => 'red,blue']], $sorted))->toBe([$a, $b])
        ->and(filteredIds($content, ['day' => ['lt' => '2026-02-01']]))->toBe([$a])
        ->and(filteredIds($content, ['day' => ['gt' => '2026-01-31T23:59:59Z']]))->toBe([$b])
        ->and(filteredIds($content, ['day' => ['between' => '2026-01-01,2026-01-31T23:59:59Z']]))->toBe([$a])
        ->and(filteredIds($content, ['starts' => ['lt' => '2026-02-01']]))->toBe([$a])
        ->and(filteredIds($content, ['starts' => ['between' => '2026-02-01,2026-02-01T23:59:59Z']]))->toBe([$b])
        ->and(filteredIds($content, ['day' => ['exists' => 'false']]))->toBe([$c]);
});

it('filters relations, links to records, and media by what they hold', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'related', 'type' => 'relations', 'label' => 'Related', 'settings' => ['models' => [$content->newsModel]]]);
    $content->addField($content->newsModel, ['apiKey' => 'more', 'type' => 'link', 'label' => 'More', 'settings' => ['models' => [$content->categoryModel]]]);
    $content->addField($content->newsModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $content->addField($content->newsModel, ['apiKey' => 'photos', 'type' => 'gallery', 'label' => 'Photos']);
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $art = $content->record($content->categoryModel, ['name' => 'Art']);
    $a = $content->record($content->newsModel, ['title' => ['ca' => 'A'], 'category' => $tech, 'more' => ['type' => 'record', 'value' => $art], 'cover' => $photo], publish: false);
    $b = $content->record($content->newsModel, ['title' => ['ca' => 'B'], 'category' => $art, 'related' => [$a], 'more' => ['type' => 'url', 'value' => 'https://example.com'], 'photos' => [$photo]], publish: false);

    expect(filteredIds($content, ['category' => $tech]))->toBe([$a])
        ->and(filteredIds($content, ['category' => ['exists' => 'false']]))->toBe([])
        ->and(filteredIds($content, ['related' => $a]))->toBe([$b])
        ->and(filteredIds($content, ['related' => ['exists' => 'false']]))->toBe([$a])
        ->and(filteredIds($content, ['more' => $art]))->toBe([$a])
        ->and(filteredIds($content, ['cover' => ['exists' => 'true']]))->toBe([$a])
        ->and(filteredIds($content, ['cover' => ['exists' => 'false']]))->toBe([$b])
        ->and(filteredIds($content, ['photos' => ['exists' => 'true']]))->toBe([$b]);
});

it('filters translated fields in the primary language, as the list shows them', function (): void {
    $content = ContentFixture::create();
    $both = $content->record($content->newsModel, ['title' => ['ca' => 'Gat', 'en' => 'Cat']], publish: false);
    $english = $content->record($content->newsModel, ['title' => ['en' => 'Gato']], publish: false, locales: ['en']);

    expect(filteredIds($content, ['title' => ['contains' => 'gat']]))->toBe([$both])
        ->and(filteredIds($content, ['title' => 'Cat']))->toBe([])
        ->and(filteredIds($content, ['title' => ['exists' => 'false']]))->toBe([$english]);
});

it('combines filters with the search, a sort, and pages', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Alfa'], 'price' => 30], publish: false);
    $bravo = $content->record($content->newsModel, ['title' => ['ca' => 'Bravo'], 'price' => 10], publish: false);
    $charlie = $content->record($content->newsModel, ['title' => ['ca' => 'Charlie'], 'price' => 20], publish: false);
    $content->record($content->newsModel, ['title' => ['ca' => 'Delta', 'en' => 'Delta'], 'price' => 40]);
    $filter = ['price' => ['lte' => '30'], 'status' => 'draft'];

    $page = filteredNews($content, ['filter' => $filter, 'search' => 'r', 'sort' => '-price', 'limit' => 1, 'offset' => 1]);

    expect(filteredIds($content, $filter, ['search' => 'r', 'sort' => '-price']))->toBe([$charlie, $bravo])
        ->and(array_column((array) json($page, 'records'), 'id'))->toBe([$bravo])
        ->and(json($page, 'total'))->toBe(2)
        ->and(filteredIds($content, [], ['sort' => 'price']))->toHaveCount(4);
});

it('refuses filters on unknown fields, with unknown operators, or on values that do not filter', function (): void {
    $content = ContentFixture::create();
    $record = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false);
    $answer = filteredNews($content, ['filter' => [
        'colour' => 'red',
        'price' => ['contains' => '1'],
        'title' => ['like' => 'x'],
        'body' => 'x',
        'featured' => ['between' => 'true'],
        'tags' => ['in' => 'red,,blue'],
        'status' => 'archived',
        'createdAt' => ['gt' => '2026-01-01'],
        'updatedAt' => ['eq' => '2026-01-01T00:00:00Z'],
    ]]);

    expect($answer->getStatusCode())->toBe(422)
        ->and(json($answer, 'errors'))->toEqualCanonicalizing([
            'filter.colour' => 'unknown',
            'filter.price' => 'invalid',
            'filter.title' => 'invalid',
            'filter.body' => 'invalid',
            'filter.featured' => 'invalid',
            'filter.tags' => 'invalid',
            'filter.status' => 'invalid',
            'filter.createdAt' => 'invalid',
            'filter.updatedAt' => 'invalid',
        ]);

    foreach ([['filter' => 'draft'], ['filter' => ['draft']], ['filter' => ['status' => 'draft'], 'ids' => [$record]]] as $input) {
        expect(json(filteredNews($content, $input), 'errors'))->toBe(['filter' => 'invalid']);
    }

    expect(json(filteredNews($content, ['filter' => ['price' => ['between' => '1,2,3']]]), 'errors'))->toBe(['filter.price' => 'invalid'])
        ->and(json(filteredNews($content, ['filter' => ['status' => ['eq' => 'draft,published']]]), 'errors'))->toBe(['filter.status' => 'invalid'])
        ->and(filteredNews($content, ['filter' => []])->getStatusCode())->toBe(200);
});

it('keeps the panel-only filters out of the Content API', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);

    $response = $content->get('/api/content/news?filter[status]=published&filter[createdAt][gt]=2026-01-01T00:00:00Z', $content->contentToken());

    expect($response->getStatusCode())->toBe(400)
        ->and(json($response, 'errors'))->toBe(['filter.status' => 'unknown', 'filter.createdAt' => 'unknown']);
});
