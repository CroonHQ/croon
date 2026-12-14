<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Database\Migrations\ClearUnpublishedPending;
use Croon\Operations\Records\PublishRecords;
use Croon\Tests\Support\ContentFixture;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs in a new person with a custom role whose scope gives these actions
 * on these models, every language, and returns their session.
 *
 * @param  array<string, list<string>>  $models  actions by model ID
 */
function pendingReviewer(ContentFixture $content, array $models, string $email = 'grace@example.com'): string
{
    $role = operation($content->paths, $content->session, 'roles.create', [
        'name' => 'Reviewers ' . $email,
        'permissions' => ['content.manage'],
        'scope' => [
            'models' => array_map(static fn(string $id, array $actions): array => ['modelId' => $id, 'actions' => $actions], array_keys($models), array_values($models)),
            'locales' => null,
        ],
    ]);
    createUser($content->paths, jsonText($role, 'role.id'), $email);

    return signIn($content->paths, $email);
}

/**
 * Sets when a record was last changed, so the order of the list does not
 * depend on how fast the test runs.
 */
function changedAt(ContentFixture $content, string $id, string $at): void
{
    $connection = (new Container($content->paths))->connection();
    $connection->execute('UPDATE ' . $connection->table('records') . ' SET updated_at = :at WHERE id = :id', ['at' => $at, 'id' => $id]);
}

/**
 * The IDs of the records `records.pending` lists.
 *
 * @return list<mixed>
 */
function pendingIds(Response $response): array
{
    return array_column((array) json($response, 'records'), 'id');
}

it('lists new and changed records across models, most recently changed first', function (): void {
    $content = ContentFixture::create();
    $published = $content->record($content->categoryModel, ['name' => 'Tech']);
    $new = $content->record($content->categoryModel, ['name' => 'Sport'], publish: false);
    $changed = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    operation($content->paths, $content->session, 'records.update', ['id' => $changed, 'version' => versionOf($content->paths, $changed), 'values' => ['title' => ['en' => 'Hi']]]);
    changedAt($content, $new, '2026-11-16 09:00:00');
    changedAt($content, $changed, '2026-11-16 10:00:00');

    $pending = operation($content->paths, $content->session, 'records.pending');

    expect($pending->getStatusCode())->toBe(200)
        ->and(pendingIds($pending))->toBe([$changed, $new])
        ->and(pendingIds($pending))->not->toContain($published)
        ->and(json($pending, 'total'))->toBe(2)
        ->and(json($pending, 'models'))->toBe([
            ['id' => $content->categoryModel, 'pending' => 1],
            ['id' => $content->newsModel, 'pending' => 1],
        ])
        ->and(json($pending, 'records.0'))->toBe([
            'id' => $changed,
            'model' => 'news',
            'modelId' => $content->newsModel,
            'title' => 'Hola',
            'status' => 'changed',
            'updatedAt' => '2026-11-16T10:00:00Z',
            'updatedBy' => ['type' => 'user', 'name' => 'Test Admin'],
        ])
        ->and(json($pending, 'records.1.status'))->toBe('draft')
        ->and(json($pending, 'records.1.title'))->toBe('Sport');

    // Saving a draft back to the values it published is not a change.
    operation($content->paths, $content->session, 'records.update', ['id' => $changed, 'version' => versionOf($content->paths, $changed), 'values' => ['title' => ['en' => 'Hello']]]);

    expect(pendingIds(operation($content->paths, $content->session, 'records.pending')))->toBe([$new]);
});

it('pages through pending records, filters them by model, and counts them alone', function (): void {
    $content = ContentFixture::create();
    $ids = [];

    foreach (range(1, 5) as $index) {
        $ids[$index] = $content->record($content->categoryModel, ['name' => "Draft {$index}"], publish: false);
        changedAt($content, $ids[$index], "2026-11-16 10:0{$index}:00");
    }

    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Nou']], publish: false);
    changedAt($content, $news, '2026-11-15 10:00:00');
    $page = static fn(array $input): Response => operation($content->paths, $content->session, 'records.pending', array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));

    expect(pendingIds($page(['limit' => 2])))->toBe([$ids[5], $ids[4]])
        ->and(pendingIds($page(['limit' => 2, 'offset' => 4])))->toBe([$ids[1], $news])
        ->and(json($page(['limit' => 2]), 'total'))->toBe(6)
        ->and(pendingIds($page(['modelId' => $content->newsModel])))->toBe([$news])
        ->and(json($page(['modelId' => $content->newsModel]), 'total'))->toBe(1)
        ->and(json($page(['modelId' => $content->newsModel]), 'models'))->toHaveCount(2)
        ->and(body($page(['limit' => 0])))->toBe([
            'records' => [],
            'total' => 6,
            'models' => [['id' => $content->categoryModel, 'pending' => 5], ['id' => $content->newsModel, 'pending' => 1]],
        ])
        ->and(json($page(['limit' => 101]), 'errors'))->toBe(['limit' => 'invalid'])
        ->and(json($page(['modelId' => 'news']), 'errors'))->toBe(['modelId' => 'invalid'])
        ->and($page(['modelId' => 'm_000000000000'])->getStatusCode())->toBe(404);
});

it('lists only the models the actor may publish', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Sport'], publish: false);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Nou']], publish: false);
    $home = $content->record($content->pageModel, ['heading' => ['ca' => 'Inici']], publish: false);
    $session = pendingReviewer($content, [
        $content->categoryModel => ['read', 'edit', 'publish'],
        $content->newsModel => ['read', 'edit'],
    ]);
    $pending = operation($content->paths, $session, 'records.pending');

    expect(pendingIds($pending))->toBe([$category])
        ->and(pendingIds($pending))->not->toContain($news)
        ->and(pendingIds($pending))->not->toContain($home)
        ->and(json($pending, 'models'))->toBe([['id' => $content->categoryModel, 'pending' => 1]])
        ->and(operation($content->paths, $session, 'records.pending', ['modelId' => $content->newsModel])->getStatusCode())->toBe(403)
        ->and(operation($content->paths, $session, 'records.pending', ['modelId' => $content->pageModel])->getStatusCode())->toBe(403);

    $writer = pendingReviewer($content, [$content->categoryModel => ['read', 'edit']], 'linus@example.com');

    expect(body(operation($content->paths, $writer, 'records.pending', ['limit' => 0])))->toBe(['records' => [], 'total' => 0, 'models' => []]);
});

it('publishes several records as records.publish does, leaving those that need fixes', function (): void {
    $content = ContentFixture::create();
    $ready = $content->record($content->categoryModel, ['name' => 'Sport'], publish: false);
    $changed = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    operation($content->paths, $content->session, 'records.update', ['id' => $changed, 'version' => versionOf($content->paths, $changed), 'values' => ['title' => ['en' => 'Hi']]]);
    $missingTitle = $content->record($content->newsModel, ['price' => 3], publish: false);
    $deleted = $content->record($content->categoryModel, ['name' => 'Gone'], publish: false);
    operation($content->paths, $content->session, 'records.delete', ['id' => $deleted]);

    $published = operation($content->paths, $content->session, 'records.publishMany', ['ids' => [$ready, $changed, $missingTitle, $deleted]]);

    expect($published->getStatusCode())->toBe(200)
        ->and(json($published, 'published'))->toBe(2)
        ->and(json($published, 'results'))->toBe([
            ['id' => $ready, 'status' => 'published'],
            ['id' => $changed, 'status' => 'published'],
            ['id' => $missingTitle, 'status' => 'invalid', 'errors' => ['title.ca' => 'required', 'title.en' => 'required']],
            ['id' => $deleted, 'status' => 'not_found'],
        ])
        ->and(json(operation($content->paths, $content->session, 'records.publish', ['id' => $missingTitle]), 'errors'))->toBe(['title.ca' => 'required', 'title.en' => 'required'])
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $changed]), 'record.published.title.en'))->toBe('Hi')
        ->and(pendingIds(operation($content->paths, $content->session, 'records.pending')))->toBe([$missingTitle]);

    // The batch is logged once, with the IDs it was sent.
    $entries = array_values(array_filter(
        (array) json(operation($content->paths, $content->session, 'operations.list'), 'entries'),
        static fn(mixed $entry): bool => is_array($entry) && $entry['operation'] === 'records.publishMany',
    ));

    expect($entries)->toHaveCount(1)
        ->and($entries[0])->toMatchArray(['operation' => 'records.publishMany', 'outcome' => 'succeeded', 'input' => ['ids' => [$ready, $changed, $missingTitle, $deleted]]]);
});

it('refuses records of a model the actor may not publish, publishing none', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Sport'], publish: false);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Nou', 'en' => 'New']], publish: false);
    $home = $content->record($content->pageModel, ['heading' => ['ca' => 'Inici']], publish: false);
    $session = pendingReviewer($content, [
        $content->categoryModel => ['read', 'edit', 'publish'],
        $content->newsModel => ['read', 'edit'],
    ]);

    $refused = operation($content->paths, $session, 'records.publishMany', ['ids' => [$category, $news]]);

    expect($refused->getStatusCode())->toBe(403)
        ->and(json($refused, 'reason'))->toBe('forbidden')
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $category]), 'record.status'))->toBe('draft');

    // A record of a model the actor cannot read is answered as missing, as records.publish does.
    $hidden = operation($content->paths, $session, 'records.publishMany', ['ids' => [$category, $home]]);

    expect(json($hidden, 'results'))->toBe([
        ['id' => $category, 'status' => 'published'],
        ['id' => $home, 'status' => 'not_found'],
    ])
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $home]), 'record.status'))->toBe('draft');
});

it('takes a bounded batch of distinct record IDs', function (): void {
    $content = ContentFixture::create();
    $ids = array_map(static fn(int $index): string => sprintf('00000000-0000-7000-8000-%012d', $index), range(1, PublishRecords::MAXIMUM + 1));
    $publish = static fn(mixed $ids): Response => operation($content->paths, $content->session, 'records.publishMany', ['ids' => $ids]);

    expect(json($publish($ids), 'errors'))->toBe(['ids' => 'too_many'])
        ->and(json($publish(array_slice($ids, 0, PublishRecords::MAXIMUM)), 'published'))->toBe(0)
        ->and(json(operation($content->paths, $content->session, 'records.publishMany'), 'errors'))->toBe(['ids' => 'required'])
        ->and(json($publish([]), 'errors'))->toBe(['ids' => 'invalid'])
        ->and(json($publish([$ids[0], $ids[0]]), 'errors'))->toBe(['ids' => 'invalid'])
        ->and(json($publish(['not-a-uuid']), 'errors'))->toBe(['ids' => 'invalid']);
});

it('shows a batch in the log only to roles that read every record in it', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Sport'], publish: false);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Secret', 'en' => 'Secret']], publish: false);
    operation($content->paths, $content->session, 'records.publishMany', ['ids' => [$category]]);
    operation($content->paths, $content->session, 'records.publishMany', ['ids' => [$category, $news]]);
    $role = operation($content->paths, $content->session, 'roles.create', [
        'name' => 'Auditors',
        'permissions' => ['content.manage', 'operations.view'],
        'scope' => ['models' => [['modelId' => $content->categoryModel, 'actions' => ['read']]], 'locales' => null],
    ]);
    createUser($content->paths, jsonText($role, 'role.id'), 'grace@example.com');
    $entries = (array) json(operation($content->paths, signIn($content->paths, 'grace@example.com'), 'operations.list', ['limit' => 100]), 'entries');
    $batches = array_values(array_filter($entries, static fn(mixed $entry): bool => is_array($entry) && $entry['operation'] === 'records.publishMany'));

    expect($batches)->toHaveCount(1)
        ->and($batches[0]['input'])->toBeNull();
});

/**
 * The pending state stored with a record.
 */
function storedPending(ContentFixture $content, string $id): int
{
    $connection = (new Container($content->paths))->connection();
    $value = $connection->fetchValue('SELECT pending FROM ' . $connection->table('records') . ' WHERE id = :id', ['id' => $id]);

    return is_numeric($value) ? (int) $value : -1;
}

it('stores whether a record is pending on every write', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Cafe', 'en' => 'Cafe'], 'price' => 3], publish: false);
    $call = static fn(string $name, array $input): Response => operation($content->paths, $content->session, $name, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
    $states = [storedPending($content, $id)];

    $call('records.publish', ['id' => $id]);
    $states[] = storedPending($content, $id);
    // A change of case or accent is a change, on every database.
    $call('records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['ca' => 'Café']]]);
    $states[] = storedPending($content, $id);
    $call('records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['ca' => 'Cafe']]]);
    $states[] = storedPending($content, $id);
    // The same values saved after the fields were reordered are not a change.
    $call('fields.reorder', ['modelId' => $content->newsModel, 'ids' => [
        $content->fields['price'], $content->fields['title'], $content->fields['featured'],
        $content->fields['tags'], $content->fields['category'], $content->fields['body'],
    ]]);
    $call('records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['price' => 3]]);
    $states[] = storedPending($content, $id);
    $call('records.unpublish', ['id' => $id]);
    $states[] = storedPending($content, $id);

    expect($states)->toBe([1, 0, 1, 0, 0, 0])
        ->and(json($call('dashboard.get', []), 'models.2.records'))->toBe(['total' => 1, 'draft' => 1, 'published' => 0, 'changed' => 0]);
});

it('leaves out a record taken off the site until its draft changes', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->categoryModel, ['name' => 'Tech']);
    $never = $content->record($content->categoryModel, ['name' => 'Sport'], publish: false);
    $update = static fn(string $name): Response => operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['name' => $name]]);

    operation($content->paths, $content->session, 'records.unpublish', ['id' => $id]);

    expect(pendingIds(operation($content->paths, $content->session, 'records.pending')))->toBe([$never])
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'record.status'))->toBe('draft');

    // Saving the same values changes nothing to review.
    $update('Tech');
    expect(storedPending($content, $id))->toBe(0);

    $update('Technology');
    changedAt($content, $id, '2026-11-18 10:00:00');
    changedAt($content, $never, '2026-11-18 09:00:00');
    $pending = operation($content->paths, $content->session, 'records.pending');

    expect(pendingIds($pending))->toBe([$id, $never])
        ->and(json($pending, 'records.0.status'))->toBe('unpublished')
        ->and(json($pending, 'records.1.status'))->toBe('draft');

    // A draft never published stays pending when saved unchanged.
    operation($content->paths, $content->session, 'records.update', ['id' => $never, 'version' => versionOf($content->paths, $never), 'values' => ['name' => 'Sport']]);
    expect(storedPending($content, $never))->toBe(1);
});

it('keeps a record pending when there is no published version to take off the site', function (): void {
    $content = ContentFixture::create();
    $never = $content->record($content->categoryModel, ['name' => 'Sport'], publish: false);
    $edited = $content->record($content->categoryModel, ['name' => 'Tech']);
    operation($content->paths, $content->session, 'records.unpublish', ['id' => $edited]);
    operation($content->paths, $content->session, 'records.update', ['id' => $edited, 'version' => versionOf($content->paths, $edited), 'values' => ['name' => 'Technology']]);

    operation($content->paths, $content->session, 'records.unpublish', ['id' => $never]);
    operation($content->paths, $content->session, 'records.unpublish', ['id' => $edited]);

    expect(storedPending($content, $never))->toBe(1)
        ->and(storedPending($content, $edited))->toBe(1);
});

it('brings an unpublished record back when its languages change', function (): void {
    $content = ContentFixture::create();
    $added = $content->record($content->categoryModel, ['name' => 'Tech'], locales: ['ca']);
    $removed = $content->record($content->categoryModel, ['name' => 'Sport'], locales: ['ca', 'en']);

    foreach ([$added, $removed] as $id) {
        operation($content->paths, $content->session, 'records.unpublish', ['id' => $id]);
    }

    operation($content->paths, $content->session, 'records.addLocale', ['id' => $added, 'version' => versionOf($content->paths, $added), 'locale' => 'en']);
    operation($content->paths, $content->session, 'records.removeLocale', ['id' => $removed, 'version' => versionOf($content->paths, $removed), 'locale' => 'en']);

    expect(storedPending($content, $added))->toBe(1)
        ->and(storedPending($content, $removed))->toBe(1);
});

it('does not bring an unpublished record back when saved unchanged after the project languages change', function (): void {
    $content = ContentFixture::create();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $content->localeStatuses(['es' => 'public']);
    $languages = static fn(string ...$codes): Response => operation($content->paths, $content->session, 'locales.update', ['locales' => array_map(
        static fn(string $code): array => ['code' => $code, 'name' => strtoupper($code), 'status' => 'public'],
        $codes,
    )]);
    $category = $content->record($content->categoryModel, ['name' => 'Tech'], locales: ['ca', 'es']);

    foreach ([$category, $news] as $id) {
        operation($content->paths, $content->session, 'records.unpublish', ['id' => $id]);
    }

    // Spanish goes, so the record's list of languages reads shorter.
    $languages('ca', 'en');
    operation($content->paths, $content->session, 'records.update', ['id' => $category, 'version' => versionOf($content->paths, $category), 'values' => ['name' => 'Tech']]);
    // In another order, translated values are stored in another order.
    $languages('en', 'ca');
    operation($content->paths, $content->session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['title' => ['ca' => 'Hola', 'en' => 'Hello']]]);

    expect(storedPending($content, $category))->toBe(0)
        ->and(storedPending($content, $news))->toBe(0);
});

it('clears the pending state of records already taken off the site', function (): void {
    $content = ContentFixture::create();
    $unpublished = $content->record($content->categoryModel, ['name' => 'Tech']);
    $never = $content->record($content->categoryModel, ['name' => 'Sport'], publish: false);
    operation($content->paths, $content->session, 'records.unpublish', ['id' => $unpublished]);
    $connection = (new Container($content->paths))->connection();
    $connection->execute('UPDATE ' . $connection->table('records') . ' SET pending = 1 WHERE id = :id', ['id' => $unpublished]);

    (new ClearUnpublishedPending())->up($connection);

    expect(storedPending($content, $unpublished))->toBe(0)
        ->and(storedPending($content, $never))->toBe(1);
});

it('lists a record whose languages alone changed', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->categoryModel, ['name' => 'Tech'], locales: ['ca']);
    operation($content->paths, $content->session, 'records.addLocale', ['id' => $id, 'version' => versionOf($content->paths, $id), 'locale' => 'en']);
    $pending = operation($content->paths, $content->session, 'records.pending');

    expect(pendingIds($pending))->toBe([$id])
        ->and(json($pending, 'records.0.status'))->toBe('changed')
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'record.status'))->toBe('changed');
});

it('stores the pending state again when the project languages change', function (): void {
    $content = ContentFixture::create();
    $content->localeStatuses(['es' => 'public']);
    $id = $content->record($content->categoryModel, ['name' => 'Tech'], locales: ['ca', 'es']);
    $languages = static fn(string ...$codes): Response => operation($content->paths, $content->session, 'locales.update', ['locales' => array_map(
        static fn(string $code): array => ['code' => $code, 'name' => strtoupper($code), 'status' => 'public'],
        $codes,
    )]);

    // Without Spanish, a save drops it from the draft: the versions read the same.
    $languages('ca', 'en');
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['name' => 'Tech']]);
    $without = storedPending($content, $id);
    // With Spanish back, the published version has it and the draft does not.
    $languages('ca', 'en', 'es');

    expect($without)->toBe(0)
        ->and(storedPending($content, $id))->toBe(1)
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'record.status'))->toBe('changed')
        ->and(pendingIds(operation($content->paths, $content->session, 'records.pending')))->toBe([$id]);
});
