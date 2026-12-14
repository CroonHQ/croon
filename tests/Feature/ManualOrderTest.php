<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Symfony\Component\HttpFoundation\Response;

/**
 * Moves a record as the fixture's admin, or as the actor behind `$credentials`.
 */
function moveRecord(ContentFixture $content, string $id, ?string $after, ?string $credentials = null): Response
{
    return operation($content->paths, $credentials ?? $content->session, 'records.move', ['id' => $id, 'after' => $after]);
}

/**
 * Switches the fixture's categories to a manual order, from their names
 * A–Z unless `$fromTitles` is false, so the records start in that order.
 */
function manualCategories(ContentFixture $content, bool $fromTitles = true): void
{
    foreach ($fromTitles ? [['by' => 'title', 'direction' => 'asc'], ['by' => 'manual']] : [['by' => 'manual']] as $order) {
        $response = operation($content->paths, $content->session, 'models.update', ['id' => $content->categoryModel, 'defaultOrder' => $order]);

        expect($response->getStatusCode())->toBe(200, (string) $response->getContent());
    }
}

/**
 * The names of the categories as the record list shows them to editors.
 *
 * @return list<mixed>
 */
function categoriesForEditors(ContentFixture $content): array
{
    $records = json(operation($content->paths, $content->session, 'records.list', ['modelId' => $content->categoryModel]), 'records');

    return array_values(array_map(static fn(mixed $record): mixed => is_array($record) && is_array($record['draft'] ?? null) ? $record['draft']['name'] ?? null : null, is_array($records) ? $records : []));
}

/**
 * The names of the published categories as the Content API lists them.
 *
 * @return list<mixed>
 */
function categoriesForSites(ContentFixture $content, string $query = ''): array
{
    $data = json($content->get('/api/content/category' . ($query === '' ? '' : "?{$query}")), 'data');

    return array_values(array_map(static fn(mixed $record): mixed => is_array($record) ? $record['name'] ?? null : null, is_array($data) ? $data : []));
}

it('reads a manual default order, without a direction, for collections only', function (): void {
    $content = ContentFixture::create();
    $update = static fn(string $model, mixed $order): Response => operation($content->paths, $content->session, 'models.update', ['id' => $model, 'defaultOrder' => $order]);

    expect(json($update($content->newsModel, ['by' => 'manual', 'direction' => 'asc']), 'errors'))->toBe(['defaultOrder.direction' => 'invalid'])
        ->and(json($update($content->newsModel, ['by' => 'manual', 'extra' => true]), 'errors'))->toBe(['defaultOrder.extra' => 'unknown'])
        ->and(json($update($content->pageModel, ['by' => 'manual']), 'errors'))->toBe(['defaultOrder' => 'invalid'])
        ->and(json($update($content->newsModel, ['by' => 'manual']), 'model.defaultOrder'))->toBe(['by' => 'manual'])
        ->and(json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'team', 'kind' => 'collection', 'label' => 'Team', 'defaultOrder' => ['by' => 'manual']]), 'model.defaultOrder'))->toBe(['by' => 'manual']);

    $file = json_decode((string) file_get_contents($content->paths->schema('models/news.json')), true);

    expect(is_array($file) ? $file['defaultOrder'] ?? null : null)->toBe(['by' => 'manual']);
});

it('keeps the order the list showed when a model switches to a manual order', function (): void {
    $content = ContentFixture::create();

    foreach (['Bravo', 'alfa', 'Charlie'] as $name) {
        $content->record($content->categoryModel, ['name' => $name]);
    }

    operation($content->paths, $content->session, 'models.update', ['id' => $content->categoryModel, 'defaultOrder' => ['by' => 'title', 'direction' => 'desc']]);
    $before = categoriesForEditors($content);
    manualCategories($content, fromTitles: false);

    expect($before)->toBe(['Charlie', 'Bravo', 'alfa'])
        ->and(categoriesForEditors($content))->toBe($before)
        ->and(categoriesForSites($content))->toBe($before);
});

it('moves a record without publishing it again, and lists new records last', function (): void {
    $content = ContentFixture::create();
    $alfa = $content->record($content->categoryModel, ['name' => 'Alfa']);
    $bravo = $content->record($content->categoryModel, ['name' => 'Bravo']);
    $charlie = $content->record($content->categoryModel, ['name' => 'Charlie']);
    manualCategories($content);

    $moved = moveRecord($content, $charlie, null);

    expect($moved->getStatusCode())->toBe(200)
        ->and(body($moved))->toBe(['id' => $charlie, 'after' => null])
        ->and(categoriesForEditors($content))->toBe(['Charlie', 'Alfa', 'Bravo'])
        ->and(categoriesForSites($content))->toBe(['Charlie', 'Alfa', 'Bravo'])
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $charlie]), 'record.status'))->toBe('published');

    moveRecord($content, $alfa, $bravo);
    $content->record($content->categoryModel, ['name' => 'Delta']);

    expect(categoriesForEditors($content))->toBe(['Charlie', 'Bravo', 'Alfa', 'Delta'])
        ->and(categoriesForSites($content))->toBe(['Charlie', 'Bravo', 'Alfa', 'Delta']);

    $log = operation($content->paths, $content->session, 'operations.list', ['limit' => 10]);
    $logged = array_filter(is_array(json($log, 'entries')) ? json($log, 'entries') : [], static fn(mixed $entry): bool => is_array($entry) && ($entry['operation'] ?? null) === 'records.move');

    expect($logged)->toHaveCount(2);
});

it('places a duplicated record right after the original', function (): void {
    $content = ContentFixture::create();
    $alfa = $content->record($content->categoryModel, ['name' => 'Alfa']);
    $bravo = $content->record($content->categoryModel, ['name' => 'Bravo']);
    $duplicate = static function (string $id, string $name) use ($content): Response {
        $copy = jsonText(operation($content->paths, $content->session, 'records.duplicate', ['id' => $id]), 'record.id');

        return operation($content->paths, $content->session, 'records.update', ['id' => $copy, 'version' => versionOf($content->paths, $copy), 'values' => ['name' => $name]]);
    };

    // Elsewhere the model's order places it: here, by name.
    operation($content->paths, $content->session, 'models.update', ['id' => $content->categoryModel, 'defaultOrder' => ['by' => 'title', 'direction' => 'desc']]);
    $duplicate($alfa, 'Charlie');

    expect(categoriesForEditors($content))->toBe(['Charlie', 'Bravo', 'Alfa']);

    manualCategories($content, fromTitles: false);
    $duplicate($bravo, 'Bravo 2');

    expect(categoriesForEditors($content))->toBe(['Charlie', 'Bravo', 'Bravo 2', 'Alfa']);
});

it('numbers the records again when no gap is left between two of them', function (): void {
    $content = ContentFixture::create();
    $first = $content->record($content->categoryModel, ['name' => 'First']);
    $second = $content->record($content->categoryModel, ['name' => 'Second']);
    $third = $content->record($content->categoryModel, ['name' => 'Third']);
    manualCategories($content);

    // Each move halves the gap after the first record; a step of 1024 runs out after ten.
    foreach (range(1, 14) as $move) {
        moveRecord($content, $move % 2 === 1 ? $third : $second, $first);
    }

    $data = json($content->get('/api/content/category'), 'data');
    $positions = array_values(array_map(static fn(mixed $record): int => is_array($record) && is_array($record['meta'] ?? null) && is_int($record['meta']['position'] ?? null) ? $record['meta']['position'] : 0, is_array($data) ? $data : []));
    $sorted = $positions;
    sort($sorted);

    expect(categoriesForEditors($content))->toBe(['First', 'Second', 'Third'])
        ->and(categoriesForSites($content))->toBe(['First', 'Second', 'Third'])
        // Three distinct positions, in the order listed: the gap was renewed, not shared.
        ->and(array_unique($positions))->toHaveCount(3)
        ->and($positions)->toBe($sorted)
        ->and($positions)->not->toContain(0);
});

it('moves records only in models with a manual order, for people who edit them', function (): void {
    $content = ContentFixture::create();
    $alfa = $content->record($content->categoryModel, ['name' => 'Alfa']);
    $bravo = $content->record($content->categoryModel, ['name' => 'Bravo']);

    expect(moveRecord($content, $alfa, $bravo)->getStatusCode())->toBe(409)
        ->and(json(moveRecord($content, $alfa, $bravo), 'reason'))->toBe('not_manual');

    manualCategories($content);
    $role = json(operation($content->paths, $content->session, 'roles.create', [
        'name' => 'Readers',
        'permissions' => ['content.manage'],
        'scope' => ['models' => [['modelId' => $content->categoryModel, 'actions' => ['read']]], 'locales' => null],
    ]), 'role.id');
    createUser($content->paths, is_string($role) ? $role : '', 'grace@example.com');
    $reader = signIn($content->paths, 'grace@example.com');

    $denied = moveRecord($content, $bravo, null, $reader);

    expect($denied->getStatusCode())->toBe(403)
        ->and(json($denied, 'reason'))->toBe('forbidden')
        ->and(categoriesForEditors($content))->toBe(['Alfa', 'Bravo']);
});

it('refuses unknown records and places outside the model', function (): void {
    $content = ContentFixture::create();
    $alfa = $content->record($content->categoryModel, ['name' => 'Alfa']);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    manualCategories($content);
    $missing = '019a8b7c-0000-7000-8000-000000000000';

    expect(moveRecord($content, $missing, null)->getStatusCode())->toBe(404)
        ->and(json(moveRecord($content, $alfa, $missing), 'errors'))->toBe(['after' => 'invalid_reference'])
        ->and(json(moveRecord($content, $alfa, $news), 'errors'))->toBe(['after' => 'invalid_reference'])
        ->and(json(moveRecord($content, $alfa, $alfa), 'errors'))->toBe(['after' => 'invalid'])
        ->and(json(operation($content->paths, $content->session, 'records.move', ['id' => $alfa]), 'errors'))->toBe(['after' => 'required'])
        ->and(json(operation($content->paths, $content->session, 'records.move', ['id' => 'nope', 'after' => 'nope']), 'errors'))->toBe(['id' => 'invalid', 'after' => 'invalid']);
});

it('serves the manual order to sites, with each record\'s position', function (): void {
    $content = ContentFixture::create();
    $alfa = $content->record($content->categoryModel, ['name' => 'Alfa']);
    $content->record($content->categoryModel, ['name' => 'Bravo']);
    $content->record($content->categoryModel, ['name' => 'Charlie']);

    expect(json($content->get('/api/content/category?sort=position'), 'errors'))->toBe(['sort' => 'invalid'])
        ->and(json($content->get("/api/content/category/{$alfa}"), 'data.meta'))->not->toHaveKey('position');

    manualCategories($content);
    $cursor = jsonText($content->get('/api/sync'), 'meta.cursor');
    $delta = $content->record($content->categoryModel, ['name' => 'Delta']);
    moveRecord($content, $alfa, $delta);

    expect(categoriesForSites($content))->toBe(['Bravo', 'Charlie', 'Delta', 'Alfa'])
        ->and(categoriesForSites($content, 'sort=position'))->toBe(['Bravo', 'Charlie', 'Delta', 'Alfa'])
        ->and(categoriesForSites($content, 'sort=-position'))->toBe(['Alfa', 'Delta', 'Charlie', 'Bravo'])
        // A sort the request names wins over the manual order.
        ->and(categoriesForSites($content, 'sort=name'))->toBe(['Alfa', 'Bravo', 'Charlie', 'Delta'])
        ->and(json($content->get("/api/content/category/{$alfa}"), 'data.meta.position'))->toBeInt();

    // A site that keeps its own copy reads the move as the record now is.
    $changes = json($content->get('/api/sync?cursor=' . urlencode($cursor)), 'data');
    $moved = array_values(array_filter(is_array($changes) ? $changes : [], static fn(mixed $entry): bool => is_array($entry) && ($entry['id'] ?? null) === $alfa));

    $record = is_array($moved[0]['record'] ?? null) ? $moved[0]['record'] : [];

    expect($moved)->toHaveCount(1)
        ->and($moved[0]['type'] ?? null)->toBe('upsert')
        ->and(is_array($record['meta'] ?? null) ? $record['meta']['position'] ?? null : null)
        ->toBe(json($content->get("/api/content/category/{$alfa}"), 'data.meta.position'));
});
