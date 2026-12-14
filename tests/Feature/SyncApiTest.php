<?php

declare(strict_types=1);

use Croon\Backups\PrivateRows;
use Croon\Container;
use Croon\Sync\SyncCursor;
use Croon\Tests\Support\ContentFixture;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/sync with these parameters, as a site would.
 *
 * @param  array<string, string>  $query
 */
function sync(ContentFixture $content, array $query = [], ?string $token = null): Response
{
    return $content->get('/api/sync' . ($query === [] ? '' : '?' . http_build_query($query)), $token);
}

/**
 * The entries of a sync answer.
 *
 * @return list<array<mixed>>
 */
function entries(Response $response): array
{
    $data = json($response, 'data');

    return is_array($data) ? array_values(array_filter($data, is_array(...))) : [];
}

/**
 * Follows a sync from `$query` until nothing more is waiting; answers every
 * entry and the last cursor.
 *
 * @param  array<string, string>  $query
 * @return array{entries: list<array<mixed>>, cursor: string}
 */
function syncAll(ContentFixture $content, array $query = [], ?string $token = null): array
{
    $entries = [];

    do {
        $response = sync($content, $query, $token);
        expect($response->getStatusCode())->toBe(200, (string) $response->getContent());
        $entries = [...$entries, ...entries($response)];
        $query = ['cursor' => jsonText($response, 'meta.cursor')] + array_intersect_key($query, ['limit' => true, 'payload' => true]);
    } while (json($response, 'meta.hasMore') === true);

    return ['entries' => $entries, 'cursor' => $query['cursor']];
}

/**
 * The entries as `type id` lines, to compare in order.
 *
 * @param  list<array<mixed>>  $entries
 * @return list<string>
 */
function entryLines(array $entries): array
{
    $text = static fn(mixed $value): string => is_string($value) ? $value : '';

    return array_map(static fn(array $entry): string => $text($entry['type'] ?? null) . ' ' . $text($entry['id'] ?? null), $entries);
}

it('lists every readable record first, in pages, then follows the changes', function (): void {
    $content = ContentFixture::create();
    $first = $content->record($content->categoryModel, ['name' => 'Cafè']);
    $second = $content->record($content->categoryModel, ['name' => 'Te']);
    $third = $content->record($content->categoryModel, ['name' => 'Pa']);
    $content->record($content->categoryModel, ['name' => 'Esborrany'], publish: false);
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);

    $page = sync($content, ['limit' => '2']);

    expect($page->getStatusCode())->toBe(200)
        ->and($page->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($page->headers->get('Cache-Control'))->toContain('no-store')
        ->and(json($page, 'meta'))->toMatchArray(['hasMore' => true, 'snapshot' => true, 'schemaChanged' => false, 'locale' => 'ca'])
        ->and(entryLines(entries($page)))->toBe(["upsert {$first}", "upsert {$second}"])
        ->and(json($page, 'data.0.record'))->toMatchArray(['id' => $first, 'model' => 'category', 'name' => 'Cafè']);

    $rest = syncAll($content, ['cursor' => jsonText($page, 'meta.cursor'), 'limit' => '2']);

    // News needs a content token; drafts are not on the site.
    expect(entryLines($rest['entries']))->toBe(["upsert {$third}"]);

    $content->record($content->categoryModel, ['name' => 'Llet']);
    $changes = syncAll($content, ['cursor' => $rest['cursor']]);

    expect($changes['entries'])->toHaveCount(1)
        ->and($changes['entries'][0]['record'] ?? null)->toMatchArray(['name' => 'Llet'])
        ->and(json(sync($content, ['cursor' => $changes['cursor']]), 'data'))->toBe([]);
});

it('says what each changed record is now, at the place of its last change', function (): void {
    $content = ContentFixture::create();
    $kept = $content->record($content->categoryModel, ['name' => 'Cafè']);
    $hidden = $content->record($content->categoryModel, ['name' => 'Te']);
    $gone = $content->record($content->categoryModel, ['name' => 'Pa']);
    $cursor = syncAll($content)['cursor'];

    operation($content->paths, $content->session, 'records.update', ['id' => $kept, 'version' => versionOf($content->paths, $kept), 'values' => ['name' => 'Cafè amb llet'], 'publish' => true]);
    operation($content->paths, $content->session, 'records.unpublish', ['id' => $hidden]);
    operation($content->paths, $content->session, 'records.delete', ['id' => $gone]);
    $born = $content->record($content->categoryModel, ['name' => 'Galetes']);
    operation($content->paths, $content->session, 'records.update', ['id' => $born, 'version' => versionOf($content->paths, $born), 'values' => ['name' => 'Esborrany nou']]);
    operation($content->paths, $content->session, 'records.publish', ['id' => $kept]);

    $page = sync($content, ['cursor' => $cursor]);

    // A draft saved after publishing does not change the published entry.
    expect(entryLines(entries($page)))->toBe(["delete {$hidden}", "delete {$gone}", "upsert {$born}", "upsert {$kept}"])
        ->and(json($page, 'data.0'))->toBe(['type' => 'delete', 'id' => $hidden, 'model' => 'category'])
        ->and(json($page, 'data.2.record.name'))->toBe('Galetes')
        ->and(json($page, 'data.3.record.name'))->toBe('Cafè amb llet');
});

it('pages through changes and serves IDs only when asked', function (): void {
    $content = ContentFixture::create();
    $cursor = syncAll($content)['cursor'];
    $ids = [
        $content->record($content->categoryModel, ['name' => 'U']),
        $content->record($content->categoryModel, ['name' => 'Dos']),
    ];

    $first = sync($content, ['cursor' => $cursor, 'limit' => '1', 'payload' => 'minimal']);

    expect(json($first, 'data'))->toBe([['type' => 'upsert', 'id' => $ids[0], 'model' => 'category']])
        ->and(json($first, 'meta.hasMore'))->toBeTrue()
        ->and(entryLines(syncAll($content, ['cursor' => jsonText($first, 'meta.cursor'), 'limit' => '1'])['entries']))
        ->toBe(["upsert {$ids[1]}"]);
});

it('reads every model with a content token and drafts with a preview token', function (): void {
    $content = ContentFixture::create();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $draft = $content->record($content->newsModel, ['title' => ['ca' => 'Esborrany']], publish: false);
    $token = $content->contentToken();
    $preview = $content->contentToken(preview: true);

    expect(entryLines(syncAll($content, [], $token)['entries']))->toBe(["upsert {$news}"])
        ->and(sync($content, ['preview' => 'true'], $token)->getStatusCode())->toBe(403)
        ->and(sync($content, [], 'crt_invalid')->getStatusCode())->toBe(401);

    $drafts = syncAll($content, ['preview' => 'true'], $preview);

    expect(entryLines($drafts['entries']))->toBe(["upsert {$news}", "upsert {$draft}"]);

    operation($content->paths, $content->session, 'records.update', ['id' => $draft, 'version' => versionOf($content->paths, $draft), 'values' => ['title' => ['ca' => 'Esborrany 2']]]);
    $changes = sync($content, ['cursor' => $drafts['cursor']], $preview);

    expect(json($changes, 'data.0.record.title'))->toBe('Esborrany 2')
        ->and(sync($content, ['cursor' => $drafts['cursor']], $token)->getStatusCode())->toBe(403)
        ->and(json(sync($content, ['cursor' => $drafts['cursor'], 'preview' => 'false'], $preview), 'errors'))->toBe(['preview' => 'cursor_mismatch']);
});

it('follows one language, with record languages and hidden languages as the Content API', function (): void {
    $content = ContentFixture::create();
    $token = $content->contentToken();
    $both = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $english = $content->record($content->newsModel, ['title' => ['en' => 'Only English']], locales: ['en']);

    $catalan = syncAll($content, [], $token);
    $inEnglish = syncAll($content, ['locale' => 'en'], $token);

    expect(entryLines($catalan['entries']))->toBe(["upsert {$both}"])
        ->and(entryLines($inEnglish['entries']))->toBe(["upsert {$both}", "upsert {$english}"])
        ->and($inEnglish['entries'][0]['record'] ?? null)->toMatchArray(['title' => 'Hello'])
        ->and(json(sync($content, ['locale' => 'es'], $token), 'errors'))->toBe(['locale' => 'invalid'])
        ->and(sync($content, ['locale' => 'es', 'preview' => 'true'], $content->contentToken(preview: true))->getStatusCode())->toBe(200)
        ->and(json(sync($content, ['cursor' => $catalan['cursor'], 'locale' => 'en'], $token), 'errors'))->toBe(['locale' => 'cursor_mismatch']);

    // Moving a record out of the language deletes it there.
    operation($content->paths, $content->session, 'records.removeLocale', ['id' => $both, 'version' => versionOf($content->paths, $both), 'locale' => 'ca']);
    operation($content->paths, $content->session, 'records.publish', ['id' => $both]);

    expect(entryLines(entries(sync($content, ['cursor' => $catalan['cursor']], $token))))->toBe(["delete {$both}"]);
});

it('flags schema changes once', function (): void {
    $content = ContentFixture::create();
    $cursor = syncAll($content)['cursor'];
    $content->addField($content->categoryModel, ['apiKey' => 'color', 'type' => 'text', 'label' => 'Colour']);

    $changed = sync($content, ['cursor' => $cursor]);

    expect(json($changed, 'meta.schemaChanged'))->toBeTrue()
        ->and(json(sync($content, ['cursor' => jsonText($changed, 'meta.cursor')]), 'meta.schemaChanged'))->toBeFalse();
});

it('expires cursors older than the change log keeps', function (): void {
    $content = ContentFixture::create();
    $old = syncAll($content)['cursor'];
    $content->record($content->categoryModel, ['name' => 'Cafè']);
    $recent = syncAll($content, ['cursor' => $old])['cursor'];
    $container = new Container($content->paths);

    expect(json(operation($content->paths, $content->session, 'sync.settings.update', ['retentionDays' => 0]), 'errors'))->toBe(['retentionDays' => 'invalid'])
        ->and(json(operation($content->paths, $content->session, 'sync.settings.update', ['retentionDays' => 7]), 'retentionDays'))->toBe(7)
        ->and(json(operation($content->paths, $content->session, 'sync.settings.get'), 'retentionDays'))->toBe(7);

    $connection = $container->connection();
    $connection->execute('UPDATE ' . $connection->table('content_changes') . " SET changed_at = '2020-01-01 00:00:00'");
    $container->changeLog()->prune();

    $expired = sync($content, ['cursor' => $old]);

    expect($expired->getStatusCode())->toBe(410)
        ->and(json($expired, 'reason'))->toBe('cursor_expired')
        ->and(sync($content, ['cursor' => $recent])->getStatusCode())->toBe(200)
        ->and(json(sync($content, ['cursor' => 'nonsense']), 'errors'))->toBe(['cursor' => 'invalid']);
});

it('writes the change log in the transaction of each write', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']], publish: false);
    operation($content->paths, $content->session, 'records.publish', ['id' => $id]);
    // Refused for a missing required value: nothing is written.
    $empty = $content->record($content->newsModel, [], publish: false);
    operation($content->paths, $content->session, 'records.publish', ['id' => $empty]);
    operation($content->paths, $content->session, 'records.delete', ['id' => $id]);

    $changes = array_map(
        static fn($change): string => $change->kind->value . ' ' . $change->recordId,
        (new Container($content->paths))->changeLog()->after(0, true, 100),
    );

    expect($changes)->toBe(["created {$id}", "published {$id}", "created {$empty}", "deleted {$id}"])
        ->and(array_map(static fn($change): int => $change->position, (new Container($content->paths))->changeLog()->after(0, false, 100)))->toBe([2, 4]);
});

it('leaves the Content API to a model named sync', function (): void {
    $content = ContentFixture::create();
    $model = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'sync', 'kind' => 'collection', 'label' => 'Sync', 'publicRead' => true]), 'model.id');

    expect($model)->toBeString()
        ->and($content->get('/api/content/sync')->getStatusCode())->toBe(200)
        ->and(json($content->get('/api/content/sync'), 'meta.total'))->toBe(0)
        ->and(request('OPTIONS', '/api/sync', $content->paths->root)->getStatusCode())->toBe(204);
});

it('expires cursors of another installation, another change log, or past its end', function (): void {
    $content = ContentFixture::create();
    $content->record($content->categoryModel, ['name' => 'Cafè']);
    $cursor = SyncCursor::decode(syncAll($content)['cursor']);
    assert($cursor !== null);
    $forged = static fn(string $installation, int $epoch, int $position): string => (new SyncCursor($installation, $epoch, $position, $cursor->schemaHash, $cursor->locale, $cursor->preview))->encode();

    expect(sync($content, ['cursor' => $cursor->encode()])->getStatusCode())->toBe(200)
        ->and(json(sync($content, ['cursor' => $forged('019a8b7c-0000-7000-8000-00000000ffff', $cursor->epoch, $cursor->position)]), 'reason'))->toBe('cursor_expired')
        ->and(sync($content, ['cursor' => $forged($cursor->installationId, $cursor->epoch + 1, $cursor->position)])->getStatusCode())->toBe(410)
        ->and(sync($content, ['cursor' => $forged($cursor->installationId, $cursor->epoch, $cursor->position + 1)])->getStatusCode())->toBe(410);

    // A restored database has no epoch (backups leave it out): a new one starts.
    $connection = (new Container($content->paths))->connection();
    $connection->execute('DELETE FROM ' . $connection->table('sync_state') . " WHERE name = 'epoch'");

    expect(sync($content, ['cursor' => $cursor->encode()])->getStatusCode())->toBe(410)
        ->and(PrivateRows::keepCondition('sync_state'))->toBe("name <> 'epoch'")
        ->and(sync($content)->getStatusCode())->toBe(200);
});
