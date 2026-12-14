<?php

declare(strict_types=1);

use Croon\Content\Record;
use Croon\Operations\OperationDenied;
use Croon\Support\Uuid;
use Croon\Tests\Support\ContentFixture;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

it('saves drafts by API name, keeps languages not sent, and publishes', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'price' => 10], publish: false);

    $updated = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['en' => 'Hello'], 'featured' => true]]);

    expect(json($updated, 'record.status'))->toBe('draft')
        ->and(json($updated, 'record.draft'))->toBe(['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'price' => 10, 'featured' => true]);

    $published = operation($content->paths, $content->session, 'records.publish', ['id' => $id]);
    expect(json($published, 'record.status'))->toBe('published');

    $changed = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['price' => null]]);
    expect(json($changed, 'record.status'))->toBe('changed')
        ->and(json($changed, 'record.published.price'))->toBe(10)
        ->and(json($changed, 'record.draft.price'))->toBeNull();

    expect(json(operation($content->paths, $content->session, 'records.unpublish', ['id' => $id]), 'record.status'))->toBe('draft');
});

it('checks every value against its field', function (): void {
    $content = ContentFixture::create();

    $response = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => [
        'title' => ['ca' => 'Hola', 'fr' => 'Salut'],
        'price' => 'ten',
        'tags' => ['green'],
        'category' => '019a8b7c-0000-7000-8000-000000000000',
        'colour' => 'red',
    ]]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe([
            'colour' => 'unknown',
            'title.fr' => 'unknown_locale',
            'price' => 'invalid',
            'tags' => 'invalid',
        ]);

    $dangling = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => [
        'category' => '019a8b7c-0000-7000-8000-000000000000',
    ]]);
    expect(json($dangling, 'errors'))->toBe(['category' => 'invalid_reference']);
});

it('publishes only with every required value in every public language', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['en' => 'Hello']], publish: false);
    $catalanOnly = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false);
    $publish = static fn(string $id): Response => operation($content->paths, $content->session, 'records.publish', ['id' => $id]);

    expect($publish($id)->getStatusCode())->toBe(422)
        ->and(json($publish($id), 'errors'))->toBe(['title.ca' => 'required'])
        ->and(json($publish($catalanOnly), 'errors'))->toBe(['title.en' => 'required']);
});

it('leaves hidden languages out of the required check, and drafts free of it', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']], publish: false);

    $saved = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['en' => null]]]);
    $content->localeStatuses(['en' => 'hidden']);
    $published = operation($content->paths, $content->session, 'records.publish', ['id' => $id]);

    expect($saved->getStatusCode())->toBe(200)
        ->and(json($saved, 'record.draft.title'))->toBe(['ca' => 'Hola'])
        ->and(json($published, 'record.status'))->toBe('published');
});

it('keeps singletons single and blocks out of the record list', function (): void {
    $content = ContentFixture::create();
    $content->record($content->pageModel, ['heading' => ['ca' => 'Inici']]);

    $second = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->pageModel, 'values' => []]);

    expect(json($second, 'reason'))->toBe('singleton_exists');
});

it('refuses a second singleton record that a create racing past the count would add', function (): void {
    $content = ContentFixture::create();
    $first = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->pageModel, 'values' => []]);
    $container = testContainer($content->paths);
    $schema = $container->liveSchema()->load();
    $model = $schema->model($content->pageModel) ?? throw new LogicException('The singleton model is missing.');

    // As a create whose count ran before the first one committed: straight to the insert.
    $race = static fn() => $container->records()->create($model, $schema, [], null, 'u_racer');

    expect($first->getStatusCode())->toBe(200)
        ->and($race)->toThrow(OperationDenied::class, 'Operation denied: singleton_exists.')
        ->and($container->records()->countForModel($content->pageModel))->toBe(1);
});

it('refuses a package record of a singleton that another request created since', function (): void {
    $content = ContentFixture::create();
    $first = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->pageModel, 'values' => []]);
    $container = testContainer($content->paths);
    $schema = $container->liveSchema()->load();
    $model = $schema->model($content->pageModel) ?? throw new LogicException('The singleton model is missing.');
    $now = '2026-12-12T10:00:00Z';

    // As an import whose replacement of the singleton's record ran before the first one committed.
    $race = static fn() => $container->records()->import(new Record(Uuid::v7(), $content->pageModel, [], null, $now, $now, null), $model, $schema, 'u_importer');

    expect($first->getStatusCode())->toBe(200)
        ->and($race)->toThrow(OperationDenied::class, 'Operation denied: singleton_exists.')
        ->and($container->records()->countForModel($content->pageModel))->toBe(1);
});

it('lists, reads, and deletes records', function (): void {
    $content = ContentFixture::create();
    $first = $content->record($content->categoryModel, ['name' => 'Tech']);
    $second = $content->record($content->categoryModel, ['name' => 'Sport'], publish: false);

    $list = operation($content->paths, $content->session, 'records.list', ['modelId' => $content->categoryModel]);

    expect(json($list, 'total'))->toBe(2)
        ->and([json($list, 'records.0.id'), json($list, 'records.1.id')])->toBe([$second, $first])
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $first]), 'record.draft.name'))->toBe('Tech')
        ->and(operation($content->paths, $content->session, 'records.delete', ['id' => $first])->getStatusCode())->toBe(200)
        ->and(operation($content->paths, $content->session, 'records.get', ['id' => $first])->getStatusCode())->toBe(404);
});

it('sorts the list by fields and dates when asked, as the Content API names them', function (): void {
    $content = ContentFixture::create();
    $list = static fn(string $sort, ?string $search = null, int $limit = 50): Response => operation(
        $content->paths,
        $content->session,
        'records.list',
        ['modelId' => $content->newsModel, 'sort' => $sort, 'limit' => $limit] + ($search === null ? [] : ['search' => $search]),
    );
    $titles = static fn(Response $answer): array => array_map(
        static fn(mixed $record): mixed => is_array($record) && is_array($record['draft'] ?? null) && is_array($record['draft']['title'] ?? null) ? $record['draft']['title']['ca'] ?? null : null,
        (array) json($answer, 'records'),
    );
    $content->record($content->newsModel, ['title' => ['ca' => 'Bravo'], 'price' => 30], publish: false);
    $content->record($content->newsModel, ['title' => ['ca' => 'alfa'], 'price' => 10], publish: false);
    $content->record($content->newsModel, ['title' => ['ca' => 'Èxit'], 'price' => 20], publish: false);

    // Titles compare in the primary language, without case or accents.
    expect($titles($list('title')))->toBe(['alfa', 'Bravo', 'Èxit'])
        ->and($titles($list('-title')))->toBe(['Èxit', 'Bravo', 'alfa'])
        ->and($titles($list('-price', limit: 2)))->toBe(['Bravo', 'Èxit'])
        ->and($list('-updatedAt,createdAt')->getStatusCode())->toBe(200)
        ->and($titles($list('')))->toBe(['Èxit', 'alfa', 'Bravo'])
        ->and($titles($list('price', search: 'a')))->toBe(['alfa', 'Bravo'])
        ->and(json($list('price', search: 'a'), 'total'))->toBe(2);

    // The person's sort never changes the model's default order.
    $schema = json(operation($content->paths, $content->session, 'schema.get'), 'models');
    $news = array_values(array_filter((array) $schema, static fn(mixed $model): bool => is_array($model) && ($model['id'] ?? null) === $content->newsModel));
    expect($news[0])->not->toHaveKey('defaultOrder');
});

it('refuses sorts that name nothing that sorts', function (): void {
    $content = ContentFixture::create();
    $record = $content->record($content->newsModel, ['title' => ['ca' => 'Primer']], publish: false);
    $list = static fn(mixed $sort, ?array $ids = null): Response => operation(
        $content->paths,
        $content->session,
        'records.list',
        ['modelId' => $content->newsModel, 'sort' => $sort] + ($ids === null ? [] : ['ids' => $ids]),
    );

    // The body has no index; `position` needs a manual order; names are API names, not IDs.
    foreach (['body', 'missing', 'position', $content->fields['price'], 'title,-nothing', ['title'], 5] as $sort) {
        expect($list($sort)->getStatusCode())->toBe(422)
            ->and(json($list($sort), 'errors'))->toBe(['sort' => 'invalid']);
    }

    expect(json($list('title', [$record]), 'errors'))->toBe(['sort' => 'invalid']);
});

it('names what relation columns link to, once for the whole page', function (): void {
    $content = ContentFixture::create();
    $related = $content->addField($content->newsModel, ['apiKey' => 'related', 'type' => 'relations', 'label' => 'Related', 'settings' => ['models' => [$content->newsModel, $content->categoryModel]]]);
    $list = static fn(array $linked = [], int $limit = 50, ?array $ids = null): Response => operation(
        $content->paths,
        $content->session,
        'records.list',
        ['modelId' => $content->newsModel, 'linked' => $linked, 'limit' => $limit] + ($ids === null ? [] : ['ids' => $ids]),
    );
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $art = $content->record($content->categoryModel, ['name' => 'Art']);
    $gone = $content->record($content->categoryModel, ['name' => 'Gone']);
    $spanish = $content->record($content->newsModel, ['title' => ['es' => 'Hola'], 'category' => $art], publish: false, locales: ['es']);
    $first = $content->record($content->newsModel, ['title' => ['ca' => 'Primer', 'en' => 'First'], 'category' => $tech, 'related' => [$spanish]], publish: false);
    $second = $content->record($content->newsModel, ['title' => ['ca' => 'Segon'], 'category' => $tech, 'related' => [$first, $spanish, $gone]], publish: false);

    // Titles are the draft's, in the primary language (Catalan) or else the record's first one.
    operation($content->paths, $content->session, 'records.update', ['id' => $tech, 'version' => versionOf($content->paths, $tech), 'values' => ['name' => 'Technology']]);
    operation($content->paths, $content->session, 'records.delete', ['id' => $gone]);

    $answer = $list([$content->fields['category'], $related]);

    expect($answer->getStatusCode())->toBe(200)
        ->and(json($answer, 'linkedTitles'))->toBe([$tech => 'Technology', $art => 'Art', $spanish => 'Hola', $first => 'Primer'])
        ->and(body($list()))->not->toHaveKey('linkedTitles')
        ->and(json($list([$content->fields['category']]), 'linkedTitles'))->toBe([$tech => 'Technology', $art => 'Art'])
        ->and(json($list([$content->fields['category']], limit: 1), 'linkedTitles'))->toHaveCount(1)
        ->and(json($list([$content->fields['category']], ids: [$second]), 'linkedTitles'))->toBe([$tech => 'Technology']);
});

it('refuses to name links of fields that are not relations', function (): void {
    $content = ContentFixture::create();
    $list = static fn(mixed $linked): Response => operation($content->paths, $content->session, 'records.list', ['modelId' => $content->newsModel, 'linked' => $linked]);

    foreach ([[$content->fields['price']], ['f_missing00000'], 'category', [1], array_fill(0, 51, $content->fields['category'])] as $linked) {
        expect($list($linked)->getStatusCode())->toBe(422)
            ->and(json($list($linked), 'errors'))->toBe(['linked' => 'invalid']);
    }
});

it('keeps models with records from being deleted', function (): void {
    $content = ContentFixture::create();
    $content->record($content->pageModel, []);

    expect(json(operation($content->paths, $content->session, 'models.delete', ['id' => $content->pageModel]), 'errors'))
        ->toBe(['id' => 'has_records']);
});

it('leaves content to roles that manage it', function (): void {
    $content = ContentFixture::create();
    createUser($content->paths, Role::Developer, 'dev@example.com');
    $create = static fn(string $session): Response => operation($content->paths, $session, 'records.create', ['modelId' => $content->categoryModel, 'values' => []]);
    $token = json(operation($content->paths, $content->session, 'tokens.create', ['name' => 'Agent', 'role' => 'admin', 'readOnly' => true]), 'secret');

    expect($create(signIn($content->paths, 'dev@example.com'))->getStatusCode())->toBe(200)
        ->and(json($create(is_string($token) ? $token : ''), 'reason'))->toBe('read_only');
});

it('treats empty text and empty lists as no value, per language too', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'tags' => ['red']], publish: false);

    $updated = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['en' => null, 'ca' => ''], 'tags' => []]]);

    expect(json($updated, 'record.draft'))->toBe(['featured' => false])
        ->and(json(operation($content->paths, $content->session, 'records.publish', ['id' => $id]), 'errors'))->toBe(['title.ca' => 'required', 'title.en' => 'required']);
});

it('fills in default values when creating a record', function (): void {
    $content = ContentFixture::create();
    operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $content->fields['price'], 'default' => 5]);

    $created = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => []]);

    expect(json($created, 'record.draft.price'))->toBe(5);
});

it('checks only the relations being saved', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola'], 'category' => $category]);
    operation($content->paths, $content->session, 'records.delete', ['id' => $category]);

    expect(operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['price' => 3]])->getStatusCode())->toBe(200)
        ->and(json(operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['category' => $category]]), 'errors'))
        ->toBe(['category' => 'invalid_reference']);
});

it('keeps a record published when only the field order changed', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola'], 'price' => 3]);
    $order = [$content->fields['price'], $content->fields['title'], $content->fields['featured'], $content->fields['tags'], $content->fields['category'], $content->fields['body']];
    operation($content->paths, $content->session, 'fields.reorder', ['modelId' => $content->newsModel, 'ids' => $order]);

    expect(json(operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['price' => 3]]), 'record.status'))->toBe('published');
});

it('refuses to switch translation on or off once a model has records', function (): void {
    $content = ContentFixture::create();
    $content->record($content->categoryModel, ['name' => 'Tech']);

    expect(json(operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->categoryModel, 'id' => $content->fields['name'], 'localized' => true]), 'errors'))
        ->toBe(['localized' => 'immutable'])
        ->and(operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->categoryModel, 'id' => $content->fields['name'], 'label' => 'Title'])->getStatusCode())->toBe(200);
});

it('reads an empty object for a translated field as no change', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false);

    $updated = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => new stdClass()]]);

    expect($updated->getStatusCode())->toBe(200)
        ->and(json($updated, 'record.draft.title'))->toBe(['ca' => 'Hola']);
});

it('checks values against the field validations', function (): void {
    $content = ContentFixture::create();
    operation($content->paths, $content->session, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => 'code', 'type' => 'text', 'label' => 'Code', 'validations' => ['length' => ['min' => 2, 'max' => 4], 'pattern' => ['regex' => '^[a-z]+$', 'description' => 'Lowercase letters']]]);
    operation($content->paths, $content->session, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => 'size', 'type' => 'text', 'label' => 'Size', 'validations' => ['values' => ['s', 'm']]]);
    operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $content->fields['price'], 'validations' => ['range' => ['min' => 0, 'max' => 100]]]);
    $create = static fn(array $values): mixed => json(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => $values]), 'errors');

    expect($create(['code' => 'a', 'size' => 'xl', 'price' => -1]))->toBe(['price' => 'too_small', 'code' => 'too_short', 'size' => 'not_allowed'])
        ->and($create(['code' => 'abcde', 'price' => 101]))->toBe(['price' => 'too_large', 'code' => 'too_long'])
        ->and($create(['code' => 'AB']))->toBe(['code' => 'pattern'])
        ->and($create(['code' => 'ab', 'size' => 'm', 'price' => 100]))->toBeNull();
});

it('keeps unique values unique among the records of a model', function (): void {
    $content = ContentFixture::create();
    $name = $content->fields['name'];
    operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->categoryModel, 'id' => $name, 'validations' => ['unique' => true]]);
    $tech = $content->record($content->categoryModel, ['name' => 'Tech'], publish: false);
    $create = static fn(string $value): mixed => json(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => $value]]), 'errors');

    expect($create('Tech'))->toBe(['name' => 'not_unique'])
        ->and($create('tech'))->toBeNull()
        ->and(operation($content->paths, $content->session, 'records.update', ['id' => $tech, 'version' => versionOf($content->paths, $tech), 'values' => ['name' => 'Tech']])->getStatusCode())->toBe(200)
        ->and(json(operation($content->paths, $content->session, 'records.update', ['id' => $tech, 'version' => versionOf($content->paths, $tech), 'values' => ['name' => 'tech']]), 'errors'))->toBe(['name' => 'not_unique']);
});

it('compares unique translated values per language', function (): void {
    $content = ContentFixture::create();
    operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $content->fields['title'], 'validations' => ['unique' => true]]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']], publish: false);
    $create = static fn(array $title): mixed => json(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => $title]]), 'errors');

    expect($create(['en' => 'Hola']))->toBeNull()
        ->and($create(['ca' => 'Adéu', 'en' => 'Hello']))->toBe(['title.en' => 'not_unique']);
});

it('turns unique on only while no two records share a value', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'U'], 'price' => 3], publish: false);
    $second = $content->record($content->newsModel, ['title' => ['ca' => 'Dos'], 'price' => 3.0], publish: false);
    $unique = static fn(): Response => operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $content->fields['price'], 'validations' => ['unique' => true]]);

    expect(json($unique(), 'errors'))->toBe(['validations.unique' => 'has_duplicates']);

    operation($content->paths, $content->session, 'records.update', ['id' => $second, 'version' => versionOf($content->paths, $second), 'values' => ['price' => 4]]);
    expect($unique()->getStatusCode())->toBe(200);
});

it('compares unique values with published versions too', function (): void {
    $content = ContentFixture::create();
    operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->categoryModel, 'id' => $content->fields['name'], 'validations' => ['unique' => true]]);
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    operation($content->paths, $content->session, 'records.update', ['id' => $tech, 'version' => versionOf($content->paths, $tech), 'values' => ['name' => 'Technology']]);

    expect(json(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Tech']]), 'errors'))
        ->toBe(['name' => 'not_unique']);
});

it('turns unique on only while no published value is shared either', function (): void {
    $content = ContentFixture::create();
    $first = $content->record($content->categoryModel, ['name' => 'Tech']);
    operation($content->paths, $content->session, 'records.update', ['id' => $first, 'version' => versionOf($content->paths, $first), 'values' => ['name' => 'Technology']]);
    $content->record($content->categoryModel, ['name' => 'Tech'], publish: false);

    expect(json(operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->categoryModel, 'id' => $content->fields['name'], 'validations' => ['unique' => true]]), 'errors'))
        ->toBe(['validations.unique' => 'has_duplicates']);
});

/**
 * The content fixture with a news field of each type added after phase 1.
 *
 * @return array{0: ContentFixture, 1: string} the fixture and the news model ID
 */
function richContent(): array
{
    $content = ContentFixture::create();

    foreach ([
        ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'settings' => ['source' => $content->fields['title']], 'validations' => ['unique' => true]],
        ['apiKey' => 'color', 'type' => 'color', 'label' => 'Color'],
        ['apiKey' => 'data', 'type' => 'json', 'label' => 'Data'],
        ['apiKey' => 'place', 'type' => 'location', 'label' => 'Place'],
        ['apiKey' => 'intro', 'type' => 'longText', 'label' => 'Intro', 'settings' => ['format' => 'markdown']],
        ['apiKey' => 'html', 'type' => 'longText', 'label' => 'HTML', 'settings' => ['format' => 'html', 'toolbar' => ['bold', 'link']], 'validations' => ['length' => ['max' => 40]]],
    ] as $field) {
        $content->addField($content->newsModel, $field);
    }

    return [$content, $content->newsModel];
}

it('stores values of the newer types as their types clean them', function (): void {
    [$content, $news] = richContent();

    $created = operation($content->paths, $content->session, 'records.create', ['modelId' => $news, 'values' => [
        'slug' => 'hello-world',
        'color' => '#FFAA00',
        'data' => ['tags' => ['a', 'b'], 'count' => 2],
        'place' => ['longitude' => 2.1686, 'latitude' => 41.3874],
        'intro' => '**Hi** <script>x</script>',
        'html' => '<p onclick="x()"><b>Hi</b> <strong>there</strong><script>alert(1)</script></p>',
    ]]);

    expect($created->getStatusCode())->toBe(200)
        ->and(json($created, 'record.draft'))->toBe([
            'featured' => false,
            'slug' => 'hello-world',
            'color' => '#ffaa00',
            'data' => ['tags' => ['a', 'b'], 'count' => 2],
            'place' => ['latitude' => 41.3874, 'longitude' => 2.1686],
            // Markdown is stored as written: the site sanitizes it when rendering.
            'intro' => '**Hi** <script>x</script>',
            'html' => '<p>Hi <strong>there</strong></p>',
        ]);
});

it('checks values of the newer types', function (): void {
    [$content, $news] = richContent();
    $content->record($news, ['slug' => 'taken'], publish: false);

    $response = operation($content->paths, $content->session, 'records.create', ['modelId' => $news, 'values' => [
        'slug' => 'Not a slug',
        'color' => '#ffaa0080',
        'place' => ['latitude' => 100, 'longitude' => 0],
        'html' => '<p>' . str_repeat('a', 41) . '</p>',
    ]]);

    expect(json($response, 'errors'))->toBe([
        'slug' => 'invalid',
        'color' => 'invalid',
        'place' => 'invalid',
        'html' => 'too_long',
    ])->and(json(operation($content->paths, $content->session, 'records.create', ['modelId' => $news, 'values' => ['slug' => 'taken']]), 'errors'))
        ->toBe(['slug' => 'not_unique']);
});

it('treats an HTML document without content as no value', function (): void {
    [$content, $news] = richContent();
    $id = $content->record($news, ['html' => '<p>Text</p>'], publish: false);

    $updated = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['html' => '<p><br></p><script>alert(1)</script>']]);

    expect($updated->getStatusCode())->toBe(200)
        ->and(json($updated, 'record.draft'))->toBe(['featured' => false]);
});

it('saves and publishes in one step when asked, keeping the draft when a value is missing', function (): void {
    $content = ContentFixture::create();
    $created = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Tech'], 'publish' => true]);
    $id = jsonText($created, 'record.id');
    $save = static fn(array $values): Response => operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => $values, 'publish' => true]);

    expect(json($created, 'record.status'))->toBe('published')
        ->and(json($created, 'publishErrors'))->toBeNull()
        ->and(json($save(['name' => 'Technology']), 'record.published.name'))->toBe('Technology');

    $refused = $save(['name' => null]);

    expect($refused->getStatusCode())->toBe(200)
        ->and(json($refused, 'publishErrors'))->toBe(['name' => 'required'])
        ->and(json($refused, 'record.status'))->toBe('changed')
        ->and(json($refused, 'record.draft'))->toBe([])
        ->and(json($refused, 'record.published.name'))->toBe('Technology')
        ->and(json(operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => [], 'publish' => 'yes']), 'errors'))
        ->toBe(['publish' => 'invalid']);

    $invalid = $save(['name' => 42]);

    expect($invalid->getStatusCode())->toBe(422)
        ->and(json($invalid, 'errors'))->toBe(['name' => 'invalid']);

    // A new record lacking a required value is created as a draft.
    $draft = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => [], 'publish' => true]);

    expect($draft->getStatusCode())->toBe(200)
        ->and(json($draft, 'publishErrors'))->toBe(['name' => 'required'])
        ->and(json($draft, 'record.status'))->toBe('draft')
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => jsonText($draft, 'record.id')]), 'record.status'))->toBe('draft');
});

it('logs a save that publishes too as one operation', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->categoryModel, ['name' => 'Tech'], publish: false);
    $before = count((array) json(operation($content->paths, $content->session, 'operations.list', ['limit' => 100]), 'entries'));

    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['name' => 'Technology'], 'publish' => true]);
    $entries = (array) json(operation($content->paths, $content->session, 'operations.list', ['limit' => 100]), 'entries');

    expect(count($entries) - $before)->toBe(1)
        ->and($entries[0])->toMatchArray(['operation' => 'records.update', 'outcome' => 'succeeded']);
});

it('answers a summary of a save when asked, without the values', function (): void {
    $content = ContentFixture::create();
    $created = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['en' => 'Hello'], 'price' => 10], 'response' => 'summary']);
    $id = jsonText($created, 'record.id');

    $updated = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['en' => 'Hello', 'ca' => 'Hola'], 'price' => 12, 'featured' => false], 'response' => 'summary']);
    $whole = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['price' => 13]]);
    $published = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['price' => 14], 'publish' => true, 'response' => 'summary']);

    expect(json($created, 'changed'))->toBe(['title.en', 'price', 'featured'])
        ->and(json($created, 'record.draft'))->toBeNull()
        ->and(json($updated, 'record'))->toMatchArray(['id' => $id, 'model' => 'news', 'status' => 'draft', 'locales' => null, 'publishedLocales' => null])
        // Values sent as they were are no change.
        ->and(json($updated, 'changed'))->toBe(['title.ca', 'price'])
        ->and(json($updated, 'record.draft'))->toBeNull()
        ->and(json($whole, 'record.draft.price'))->toBe(13)
        ->and(json($whole, 'changed'))->toBeNull()
        ->and(json($published, 'record.status'))->toBe('published')
        ->and(json($published, 'changed'))->toBe(['price'])
        ->and(json(operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => [], 'response' => 'brief']), 'errors'))->toBe(['response' => 'invalid'])
        ->and(json(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'response' => 7]), 'errors'))->toBe(['response' => 'invalid']);
});

it('reads only the versions, fields, and languages asked for', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'price' => 10, 'body' => 'Long text']);
    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['price' => 12]]);
    $get = static fn(array $input): Response => operation($content->paths, $content->session, 'records.get', ['id' => $id] + array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
    $draft = $get(['versions' => 'draft', 'fields' => ['title', 'price'], 'locales' => ['ca']]);
    $published = $get(['versions' => 'published']);
    $list = operation($content->paths, $content->session, 'records.list', ['modelId' => $content->newsModel, 'fields' => []]);
    $record = json($list, 'records.0');

    expect(json($draft, 'record.draft'))->toBe(['title' => ['ca' => 'Hola'], 'price' => 12])
        ->and(json($draft, 'record.title'))->toBe('Hola')
        ->and(json($draft, 'record.published'))->toBeNull()
        ->and(json($draft, 'record.status'))->toBe('changed')
        ->and(json($draft, 'editors'))->toBeArray()
        ->and(json($published, 'record.published.price'))->toBe(10)
        ->and(json($published, 'record.draft'))->toBeNull()
        ->and(json($published, 'record.title'))->toBeNull()
        ->and(is_array($record) ? array_keys($record) : null)->toBe(['id', 'model', 'status', 'locales', 'title', 'publishedLocales', 'meta', 'sample'])
        ->and(json($get(['versions' => 'all', 'fields' => 'title', 'locales' => ['EN!']]), 'errors'))->toBe(['versions' => 'invalid', 'fields' => 'invalid', 'locales' => 'invalid'])
        ->and(json($get(['fields' => ['title', 'colour']]), 'errors'))->toBe(['fields.1' => 'unknown'])
        ->and(json(operation($content->paths, $content->session, 'records.list', ['modelId' => $content->newsModel, 'locales' => []]), 'errors'))->toBe(['locales' => 'invalid']);
});

it('answers a summary of other writes of one record when asked', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']], publish: false);
    $call = static fn(string $name, array $input): Response => operation($content->paths, $content->session, $name, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY) + ['id' => $id, 'version' => versionOf($content->paths, $id), 'response' => 'summary']);

    foreach ([
        ['records.publish', [], 'published'],
        ['records.unpublish', [], 'draft'],
        ['records.removeLocale', ['locale' => 'es'], 'draft'],
        ['records.addLocale', ['locale' => 'es'], 'draft'],
        ['records.duplicate', [], 'draft'],
    ] as [$name, $input, $status]) {
        $answer = $call($name, $input);

        expect(json($answer, 'record.status'))->toBe($status, $name)
            ->and(json($answer, 'record.draft'))->toBeNull()
            ->and(body($answer))->toHaveKeys(['record'])
            ->and(body($answer))->not->toHaveKeys(['editors', 'changed']);
    }

    operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['ca' => 'Hola', 'en' => 'Changed']]]);
    $revisions = json(operation($content->paths, $content->session, 'records.revisions', ['id' => $id]), 'revisions');
    $oldest = is_array($revisions) ? end($revisions) : null;
    $restored = $call('records.restoreRevision', ['id' => is_array($oldest) && is_string($oldest['id'] ?? null) ? $oldest['id'] : '']);

    expect(json($restored, 'record.draft'))->toBeNull()
        ->and(json($restored, 'changed'))->toContain('title.en');

    expect(json($call('records.publish', ['response' => 'everything']), 'errors'))->toBe(['response' => 'invalid'])
        ->and(json($call('records.addLocale', ['locale' => 'es', 'response' => 1]), 'errors'))->toBe(['response' => 'invalid']);
});
