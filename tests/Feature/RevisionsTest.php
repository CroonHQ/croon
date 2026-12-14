<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Content\ChangeOrigin;
use Croon\Content\Record;
use Croon\Tests\Support\ContentFixture;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs in a new person whose role gives these actions on the news model,
 * every language, and returns their session.
 *
 * @param  list<string>  $actions
 */
function historyRole(ContentFixture $content, array $actions, string $email): string
{
    $role = operation($content->paths, $content->session, 'roles.create', [
        'name' => 'History ' . $email,
        'permissions' => ['content.manage'],
        'scope' => ['models' => [['modelId' => $content->newsModel, 'actions' => $actions]], 'locales' => null],
    ]);
    createUser($content->paths, jsonText($role, 'role.id'), $email);

    return signIn($content->paths, $email);
}

/**
 * The revisions `records.revisions` lists for a record, newest first.
 *
 * @return list<array<mixed>>
 */
function revisionsOf(ContentFixture $content, string $id, ?string $session = null): array
{
    $revisions = json(operation($content->paths, $session ?? $content->session, 'records.revisions', ['id' => $id]), 'revisions');

    return is_array($revisions) ? array_values(array_filter($revisions, is_array(...))) : [];
}

function historyNews(ContentFixture $content, string $title, bool $publish = false): string
{
    return $content->record($content->newsModel, ['title' => ['ca' => $title, 'en' => $title]], $publish);
}

it('keeps a revision of every creation, save, publication, and unpublication, with who and why', function (): void {
    $content = ContentFixture::create();
    $id = historyNews($content, 'Hola');
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['en' => 'Hello']]]);
    operation($content->paths, $content->session, 'records.publish', ['id' => $id]);
    operation($content->paths, $content->session, 'records.unpublish', ['id' => $id]);

    $revisions = revisionsOf($content, $id);

    expect(array_column($revisions, 'action'))->toBe(['unpublished', 'published', 'saved', 'created'])
        ->and(array_column($revisions, 'origin'))->toBe(['edit', 'edit', 'edit', 'edit'])
        ->and(array_column($revisions, 'status'))->toBe(['draft', 'published', 'draft', 'draft'])
        ->and($revisions[0]['actor'])->toBe(['type' => 'user', 'name' => 'Test Admin'])
        ->and($revisions[0]['createdAt'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
});

it('adds no revision for a save that leaves the draft as it was', function (): void {
    $content = ContentFixture::create();
    $id = historyNews($content, 'Hola');
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['ca' => 'Hola']]]);

    expect(revisionsOf($content, $id))->toHaveCount(1);
});

it('reads a revision with its values by API name, and pages through the history', function (): void {
    $content = ContentFixture::create();
    $id = historyNews($content, 'Hola');
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['ca' => 'Adéu'], 'price' => 5]]);
    $first = revisionsOf($content, $id)[1];

    $revision = operation($content->paths, $content->session, 'records.revision', ['id' => $first['id']]);
    $page = operation($content->paths, $content->session, 'records.revisions', ['id' => $id, 'limit' => 1]);
    $next = operation($content->paths, $content->session, 'records.revisions', ['id' => $id, 'limit' => 1, 'before' => json($page, 'next')]);

    expect($revision->getStatusCode())->toBe(200)
        ->and(json($revision, 'revision.recordId'))->toBe($id)
        ->and(json($revision, 'revision.action'))->toBe('created')
        ->and(json($revision, 'revision.values'))->toBe(['title' => ['ca' => 'Hola', 'en' => 'Hola'], 'featured' => false])
        ->and(json($page, 'revisions.0.action'))->toBe('saved')
        ->and(json($next, 'revisions.0.id'))->toBe($first['id'])
        ->and(operation($content->paths, $content->session, 'records.revisions', ['id' => $id, 'limit' => 0])->getStatusCode())->toBe(422);
});

it('restores a revision into the draft without publishing it', function (): void {
    $content = ContentFixture::create();
    $id = historyNews($content, 'Hola', publish: true);
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['ca' => 'Adéu'], 'price' => 5]]);
    $published = revisionsOf($content, $id)[1];

    $restored = operation($content->paths, $content->session, 'records.restoreRevision', ['id' => $published['id'], 'version' => versionOf($content->paths, $id)]);
    $latest = revisionsOf($content, $id)[0];

    expect($restored->getStatusCode())->toBe(200)
        ->and(json($restored, 'record.draft'))->toBe(['title' => ['ca' => 'Hola', 'en' => 'Hola'], 'featured' => false])
        ->and(json($restored, 'record.status'))->toBe('published')
        ->and($latest['action'])->toBe('saved')
        ->and($latest['origin'])->toBe('restore');

    // A draft changed since the publication comes back as a change to publish.
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['ca' => 'Bon dia']]]);
    $back = operation($content->paths, $content->session, 'records.restoreRevision', ['id' => revisionsOf($content, $id)[2]['id'], 'version' => versionOf($content->paths, $id)]);

    expect(json($back, 'record.draft'))->toBe(['title' => ['ca' => 'Adéu', 'en' => 'Hola'], 'price' => 5, 'featured' => false])
        ->and(json($back, 'record.status'))->toBe('changed')
        ->and(json($back, 'record.published'))->toBe(['title' => ['ca' => 'Hola', 'en' => 'Hola'], 'featured' => false]);
});

it('refuses to restore values that are no longer valid', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola'], 'category' => $category], publish: false);
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['category' => null]]);
    operation($content->paths, $content->session, 'records.delete', ['id' => $category]);

    $restored = operation($content->paths, $content->session, 'records.restoreRevision', ['id' => revisionsOf($content, $id)[1]['id'], 'version' => versionOf($content->paths, $id)]);

    expect($restored->getStatusCode())->toBe(422)
        ->and(json($restored, 'errors.category'))->toBe('invalid_reference')
        ->and(revisionsOf($content, $id))->toHaveCount(2);
});

it('shows the history to readers, restores only for editors, and hides it from others', function (): void {
    $content = ContentFixture::create();
    $id = historyNews($content, 'Hola');
    $revision = revisionsOf($content, $id)[0]['id'];
    $reader = historyRole($content, ['read'], 'reader@example.com');
    $editor = historyRole($content, ['read', 'edit'], 'editor@example.com');
    $role = operation($content->paths, $content->session, 'roles.create', [
        'name' => 'Categories only',
        'permissions' => ['content.manage'],
        'scope' => ['models' => [['modelId' => $content->categoryModel, 'actions' => ['read']]], 'locales' => null],
    ]);
    createUser($content->paths, jsonText($role, 'role.id'), 'outsider@example.com');
    $outsider = signIn($content->paths, 'outsider@example.com');

    expect(revisionsOf($content, $id, $reader))->toHaveCount(1)
        ->and(operation($content->paths, $reader, 'records.revision', ['id' => $revision])->getStatusCode())->toBe(200)
        ->and(operation($content->paths, $reader, 'records.restoreRevision', ['id' => $revision, 'version' => versionOf($content->paths, $id)])->getStatusCode())->toBe(403)
        ->and(operation($content->paths, $editor, 'records.restoreRevision', ['id' => $revision, 'version' => versionOf($content->paths, $id)])->getStatusCode())->toBe(200)
        ->and(operation($content->paths, $outsider, 'records.revisions', ['id' => $id])->getStatusCode())->toBe(404)
        ->and(operation($content->paths, $outsider, 'records.revision', ['id' => $revision])->getStatusCode())->toBe(404);
});

it('keeps the newest revisions and the one sites see', function (): void {
    $content = ContentFixture::create();
    expect(json(operation($content->paths, $content->session, 'project.settings.update', ['keepRevisions' => 3]), 'settings.keepRevisions'))->toBe(3)
        ->and(operation($content->paths, $content->session, 'project.settings.update', ['keepRevisions' => 501])->getStatusCode())->toBe(422);

    $id = historyNews($content, 'v0', publish: true);

    foreach (range(1, 5) as $version) {
        operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['ca' => "v{$version}"]]]);
    }

    $revisions = revisionsOf($content, $id);

    expect(array_column($revisions, 'action'))->toBe(['saved', 'saved', 'saved', 'published'])
        ->and(json(operation($content->paths, $content->session, 'records.revision', ['id' => $revisions[3]['id']]), 'revision.values.title.ca'))->toBe('v0');

    operation($content->paths, $content->session, 'records.unpublish', ['id' => $id]);

    expect(array_column(revisionsOf($content, $id), 'action'))->toBe(['unpublished', 'saved', 'saved']);
});

it('labels revisions written by package imports and seeders', function (): void {
    $content = ContentFixture::create();
    $id = historyNews($content, 'Hola', publish: true);
    $container = new Container($content->paths);
    $schema = $container->liveSchema()->load();
    $model = $schema->model($content->newsModel) ?? throw new LogicException('No news model.');
    $record = $container->records()->find($id) ?? throw new LogicException('No record.');
    $changed = new Record($record->id, $record->modelId, ['x' => 1] + $record->draft, $record->published, $record->createdAt, $record->updatedAt, $record->publishedAt, createdBy: $record->createdBy, updatedBy: $record->updatedBy);

    $container->records()->withOrigin(ChangeOrigin::Import)->import($changed, $model, $schema, 'someone');
    $imported = $container->records()->find($id);
    $container->records()->withOrigin(ChangeOrigin::Seed)->unpublish($imported, $model, $schema, 'someone');

    $revisions = revisionsOf($content, $id);

    expect(array_column($revisions, 'action'))->toBe(['unpublished', 'imported', 'published', 'created'])
        ->and(array_column($revisions, 'origin'))->toBe(['seed', 'import', 'edit', 'edit']);
});

it('deletes a record history with the record', function (): void {
    $content = ContentFixture::create();
    $id = historyNews($content, 'Hola');
    $revision = revisionsOf($content, $id)[0]['id'];
    operation($content->paths, $content->session, 'records.delete', ['id' => $id]);

    $read = operation($content->paths, $content->session, 'records.revision', ['id' => $revision]);

    expect($read->getStatusCode())->toBe(Response::HTTP_NOT_FOUND);
});
