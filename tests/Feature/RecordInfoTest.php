<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Tests\Support\ContentFixture;
use Croon\Users\Role;

it('finds records by a text in their title, a page at a time', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Technology']);
    $content->record($content->categoryModel, ['name' => 'Sport']);
    $biotech = $content->record($content->categoryModel, ['name' => 'Bio_TECH'], publish: false);
    $search = static fn(mixed $search, int $limit = 50, int $offset = 0, mixed $ids = null): Symfony\Component\HttpFoundation\Response => operation($content->paths, $content->session, 'records.list', array_filter(
        ['modelId' => $content->categoryModel, 'search' => $search, 'limit' => $limit, 'offset' => $offset, 'ids' => $ids],
        static fn(mixed $value): bool => $value !== null,
    ));

    $found = $search(' tech ');
    $page = $search('tech', limit: 1, offset: 1);

    expect(array_column((array) json($found, 'records'), 'id'))->toBe([$biotech, $tech])
        ->and(json($found, 'total'))->toBe(2)
        ->and(array_column((array) json($page, 'records'), 'id'))->toBe([$tech])
        ->and(json($page, 'total'))->toBe(2)
        ->and(json($search('o_t'), 'total'))->toBe(1)
        ->and(json($search('%'), 'total'))->toBe(0)
        ->and(json($search(''), 'total'))->toBe(3)
        ->and(json($search(str_repeat('a', 101)), 'errors'))->toBe(['search' => 'too_long'])
        ->and(json($search(['tech']), 'errors'))->toBe(['search' => 'invalid'])
        ->and(json($search('tech', ids: [$tech]), 'errors'))->toBe(['search' => 'invalid']);
});

it('finds titles without regard to case or accents', function (): void {
    $content = ContentFixture::create();
    $school = $content->record($content->categoryModel, ['name' => 'École'], publish: false);
    $content->record($content->categoryModel, ['name' => 'Escola'], publish: false);

    foreach (['école', 'ecole', 'ÉCOLE', 'Ecole'] as $text) {
        expect(array_column((array) json(operation($content->paths, $content->session, 'records.list', ['modelId' => $content->categoryModel, 'search' => $text]), 'records'), 'id'))
            ->toBe([$school]);
    }
});

it('searches translated titles in every language, and the title field when the model names one', function (): void {
    $content = ContentFixture::create();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Notícia', 'en' => 'Breaking news'], 'body' => 'Tech'], publish: false);
    $search = static fn(string $text): mixed => json(operation($content->paths, $content->session, 'records.list', ['modelId' => $content->newsModel, 'search' => $text]), 'total');

    expect($search('breaking'))->toBe(1)
        ->and($search('noticia'))->toBe(1)
        ->and($search('NOTÍCIA'))->toBe(1)
        ->and($search('tech'))->toBe(0);

    operation($content->paths, $content->session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['title' => ['en' => 'Later']]]);
    expect($search('breaking'))->toBe(0);
});

it('lists the records that link to a record, in either version', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $first = $content->record($content->newsModel, ['title' => ['ca' => 'U', 'en' => 'One'], 'category' => $tech]);
    $second = $content->record($content->newsModel, ['title' => ['ca' => 'Dos'], 'category' => $tech], publish: false);
    $unrelated = $content->record($content->newsModel, ['title' => ['ca' => 'Tres']], publish: false);
    operation($content->paths, $content->session, 'records.update', ['id' => $first, 'version' => versionOf($content->paths, $first), 'values' => ['category' => null]]);
    $links = operation($content->paths, $content->session, 'records.links', ['id' => $tech]);

    expect($links->getStatusCode())->toBe(200)
        ->and(array_column(array_column((array) json($links, 'links'), 'record'), 'id'))->toEqualCanonicalizing([$first, $second])
        ->and(json($links, 'links.0.modelId'))->toBe($content->newsModel)
        ->and(json($links, 'total'))->toBe(2)
        ->and(json(operation($content->paths, $content->session, 'records.links', ['id' => $unrelated]), 'total'))->toBe(0)
        ->and(operation($content->paths, $content->session, 'records.links', ['id' => '019a8b7c-0000-7000-8000-000000000000'])->getStatusCode())->toBe(404);
});

it('lists at most 50 linking records, and counts them all', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);

    foreach (range(1, 52) as $number) {
        $content->record($content->newsModel, ['title' => ['ca' => "Notícia {$number}"], 'category' => $tech], publish: false);
    }

    $links = operation($content->paths, $content->session, 'records.links', ['id' => $tech]);

    expect(count((array) json($links, 'links')))->toBe(50)
        ->and(json($links, 'total'))->toBe(52);
});

it('leaves searching and links to roles that read content', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    createUser($content->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($content->paths, 'grace@example.com');

    expect(json(operation($content->paths, $editor, 'records.list', ['modelId' => $content->categoryModel, 'search' => 'te']), 'total'))->toBe(1)
        ->and(operation($content->paths, $editor, 'records.links', ['id' => $tech])->getStatusCode())->toBe(200)
        ->and(request('POST', '/api/admin/records.links', $content->paths->root, json: (string) json_encode(['id' => $tech]))->getStatusCode())->toBe(401);
});

it('says who created and last edited a record, and when it was first published', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->categoryModel, ['name' => 'Tech'], publish: false);
    $draft = operation($content->paths, $content->session, 'records.get', ['id' => $id]);

    expect(json($draft, 'editors'))->toBe(['createdBy' => ['type' => 'user', 'name' => 'Test Admin'], 'updatedBy' => ['type' => 'user', 'name' => 'Test Admin']])
        ->and(json($draft, 'record.meta.firstPublishedAt'))->toBeNull();

    $first = json(operation($content->paths, $content->session, 'records.publish', ['id' => $id]), 'record.meta.firstPublishedAt');
    operation($content->paths, $content->session, 'records.unpublish', ['id' => $id]);
    $again = operation($content->paths, $content->session, 'records.publish', ['id' => $id]);

    expect($first)->toBeString()
        ->and(json($again, 'record.meta.firstPublishedAt'))->toBe($first)
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'record.meta.firstPublishedAt'))->toBe($first);
});

it('names API tokens that edited a record only to those who manage tokens', function (): void {
    $content = ContentFixture::create();
    $secret = json(operation($content->paths, $content->session, 'tokens.create', ['name' => 'Importer', 'role' => 'editor', 'readOnly' => false]), 'secret');
    $token = is_string($secret) ? $secret : throw new LogicException('No token.');
    $id = json(operation($content->paths, $token, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Imported']]), 'record.id');
    createUser($content->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($content->paths, 'grace@example.com');
    $updated = operation($content->paths, $editor, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['name' => 'Edited']]);

    expect(json($updated, 'editors'))->toBe(['createdBy' => ['type' => 'token', 'name' => null], 'updatedBy' => ['type' => 'user', 'name' => 'Test Editor']])
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'editors.createdBy'))->toBe(['type' => 'token', 'name' => 'Importer']);
});

it('shows nobody for editors that no longer exist', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->categoryModel, ['name' => 'Tech']);
    $connection = (new Container($content->paths))->connection();
    $connection->execute('UPDATE ' . $connection->table('records') . " SET created_by = 'gone' WHERE id = :id", ['id' => $id]);

    expect(json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'editors.createdBy'))->toBeNull();
});
