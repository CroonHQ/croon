<?php

declare(strict_types=1);

use Croon\Config\Environment;
use Croon\Config\SchemaEditing;
use Croon\Paths;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * An installed temporary installation with a signed-in developer.
 *
 * @return array{0: Paths, 1: string}
 */
function developerSession(Environment $environment = Environment::Development, SchemaEditing $editing = SchemaEditing::Open): array
{
    $paths = TemporaryInstallation::create(installed: true, environment: $environment, schemaEditing: $editing);
    createUser($paths, Role::Developer);

    return [$paths, signIn($paths)];
}

/**
 * @param  array<string, mixed>  $input
 */
function createdSchemaId(Paths $paths, string $session, string $name, array $input): string
{
    $response = operation($paths, $session, $name, $input);
    $id = json($response, $name === 'models.create' ? 'model.id' : 'field.id');

    return is_string($id) ? $id : throw new LogicException("{$name} failed: " . $response->getContent());
}

it('builds a schema through the API and keeps it in files', function (): void {
    [$paths, $session] = developerSession();

    $categories = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'category', 'kind' => 'collection', 'label' => 'Categories']);
    $news = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News', 'description' => 'Press releases']);
    $title = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $news, 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true, 'localized' => true]);
    $category = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $news, 'apiKey' => 'category', 'type' => 'relation', 'label' => 'Category', 'settings' => ['models' => [$categories]]]);
    $status = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $news, 'apiKey' => 'state', 'type' => 'select', 'label' => 'State', 'position' => 0, 'default' => 'draft', 'settings' => ['options' => [['value' => 'draft', 'label' => 'Draft'], ['value' => 'done', 'label' => 'Done']]]]);

    $schema = operation($paths, $session, 'schema.get');

    expect(json($schema, 'models.1.apiKey'))->toBe('news')
        ->and([json($schema, 'models.1.fields.0.id'), json($schema, 'models.1.fields.1.id'), json($schema, 'models.1.fields.2.id')])
        ->toBe([$status, $title, $category])
        ->and(is_file($paths->schema('models/news.json')))->toBeTrue()
        ->and(json(operation($paths, $session, 'schema.status'), 'inSync'))->toBeTrue();
});

it('renames, reorders, and removes', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);
    $first = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title']);
    $second = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'summary', 'type' => 'longText', 'label' => 'Summary']);

    operation($paths, $session, 'models.update', ['id' => $model, 'apiKey' => 'articles', 'label' => 'Articles']);
    operation($paths, $session, 'fields.update', ['modelId' => $model, 'id' => $first, 'label' => 'Headline', 'validations' => ['length' => ['max' => 120]]]);
    operation($paths, $session, 'fields.reorder', ['modelId' => $model, 'ids' => [$second, $first]]);
    $schema = operation($paths, $session, 'schema.get');

    expect(is_file($paths->schema('models/news.json')))->toBeFalse()
        ->and(json($schema, 'models.0.apiKey'))->toBe('articles')
        ->and(json($schema, 'models.0.fields.1.label'))->toBe('Headline')
        ->and(json($schema, 'models.0.fields.1.validations.length.max'))->toBe(120)
        ->and(json($schema, 'models.0.fields.0.id'))->toBe($second);

    operation($paths, $session, 'fields.delete', ['modelId' => $model, 'id' => $second]);
    expect(json(operation($paths, $session, 'schema.get'), 'models.0.fields.1'))->toBeNull();

    expect(operation($paths, $session, 'models.delete', ['id' => $model])->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $session, 'schema.get'), 'models'))->toBe([]);
});

it('explains why a change is refused', function (): void {
    [$paths, $session] = developerSession();
    $people = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'person', 'kind' => 'collection', 'label' => 'People']);
    $news = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);
    $author = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $news, 'apiKey' => 'author', 'type' => 'relation', 'label' => 'Author', 'settings' => ['models' => [$people]]]);
    $hero = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'hero', 'kind' => 'block', 'label' => 'Hero']);

    $refusals = [
        ['models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'Again'], ['apiKey' => 'taken']],
        ['models.update', ['id' => $news, 'kind' => 'singleton'], ['kind' => 'immutable']],
        ['models.delete', ['id' => $people], ['id' => 'in_use']],
        ['fields.create', ['modelId' => $news, 'apiKey' => 'author', 'type' => 'text', 'label' => 'Author'], ['apiKey' => 'taken']],
        ['fields.create', ['modelId' => $news, 'apiKey' => 'hero', 'type' => 'relation', 'label' => 'Hero', 'settings' => ['models' => [$hero]]], ['settings' => 'invalid_reference']],
        ['models.create', ['apiKey' => 'nEWS', 'kind' => 'collection', 'label' => 'Shouting'], ['apiKey' => 'taken']],
        ['models.create', ['apiKey' => 'pages', 'kind' => 'collection', 'label' => 'Pages', 'fields' => []], ['fields' => 'unknown']],
        ['fields.create', ['modelId' => $news, 'id' => 'f_chosen000000', 'apiKey' => 'slug', 'type' => 'text', 'label' => 'Slug'], ['id' => 'unknown']],
        ['fields.create', ['modelId' => $news, 'apiKey' => 'slug', 'type' => 'text', 'label' => 'Slug', 'required' => null], ['required' => 'invalid']],
        ['fields.create', ['modelId' => $news, 'apiKey' => 'tags', 'type' => 'multiSelect', 'label' => 'Tags'], ['settings.options' => 'required']],
        ['fields.update', ['modelId' => $news, 'id' => $author, 'type' => 'text'], ['type' => 'immutable']],
        ['fields.reorder', ['modelId' => $news, 'ids' => []], ['ids' => 'invalid']],
    ];

    foreach ($refusals as [$name, $input, $errors]) {
        $response = operation($paths, $session, $name, $input);

        expect($response->getStatusCode())->toBe(422, $name)
            ->and(json($response, 'errors'))->toBe($errors, $name);
    }

    expect(operation($paths, $session, 'fields.delete', ['modelId' => $news, 'id' => 'f_missing00000'])->getStatusCode())->toBe(404);
});

it('refuses schema changes while schema editing is locked', function (Environment $environment): void {
    [$paths, $session] = developerSession($environment, SchemaEditing::Locked);

    $response = operation($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);

    expect($response->getStatusCode())->toBe(403)
        ->and(json($response, 'reason'))->toBe('schema_locked')
        ->and(json(operation($paths, $session, 'schema.status'), 'editable'))->toBeFalse();
})->with([Environment::Development, Environment::Production]);

it('lets a production installation change its schema while editing is open', function (): void {
    [$paths, $session] = developerSession(Environment::Production, SchemaEditing::Open);
    $status = operation($paths, $session, 'schema.status');

    expect(operation($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News'])->getStatusCode())->toBe(200)
        ->and(json($status, 'environment'))->toBe('production')
        ->and(json($status, 'schemaEditing'))->toBe('open')
        ->and(json($status, 'editable'))->toBeTrue();
});

it('lets every signed-in role read the schema but only developers change it', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Editor);
    $session = signIn($paths);

    expect(operation($paths, $session, 'schema.get')->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']), 'reason'))->toBe('forbidden');
});

it('notices files changed outside the panel', function (): void {
    [$paths, $session] = developerSession();
    createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);
    $file = $paths->schema('models/news.json');
    file_put_contents($file, str_replace('"News"', '"Latest news"', (string) file_get_contents($file)));

    expect(json(operation($paths, $session, 'schema.status'), 'inSync'))->toBeFalse();
});

it('refuses changes while the files are invalid', function (): void {
    [$paths, $session] = developerSession();
    mkdir($paths->schema('models'), recursive: true);
    file_put_contents($paths->schema('models/broken.json'), '{');

    $response = operation($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);

    expect($response->getStatusCode())->toBe(409)
        ->and(json($response, 'schemaErrors'))->toBe(['models/broken.json' => 'invalid_json'])
        ->and(json(operation($paths, $session, 'schema.status'), 'valid'))->toBeFalse();
});

it('refuses edits while changes from outside the panel are pending', function (): void {
    [$paths, $session] = developerSession();
    createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);
    $file = $paths->schema('models/news.json');
    file_put_contents($file, str_replace('"News"', '"Latest news"', (string) file_get_contents($file)));

    $refused = operation($paths, $session, 'models.create', ['apiKey' => 'pages', 'kind' => 'collection', 'label' => 'Pages']);

    expect($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'reason'))->toBe('changes_pending')
        ->and(json(operation($paths, $session, 'schema.status'), 'inSync'))->toBeFalse();
});

it('appends a field whose position is past the end', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);
    createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title']);
    createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'summary', 'type' => 'text', 'label' => 'Summary', 'position' => 99]);

    expect(json(operation($paths, $session, 'schema.get'), 'models.0.fields.1.apiKey'))->toBe('summary');
});

it('sets the content languages, primary first', function (): void {
    [$paths, $session] = developerSession();
    $locales = [
        ['code' => 'ca', 'name' => 'Català', 'status' => 'public'],
        ['code' => 'es', 'name' => 'Español', 'status' => 'hidden'],
        ['code' => 'pt-BR', 'name' => 'Português (Brasil)', 'status' => 'public'],
    ];
    $update = static fn(mixed $locales): mixed => json(operation($paths, $session, 'locales.update', ['locales' => $locales]), 'errors');

    expect(json(operation($paths, $session, 'schema.get'), 'locales'))->toBe([['code' => 'en', 'name' => 'English', 'status' => 'public']])
        ->and(operation($paths, $session, 'locales.update', ['locales' => $locales])->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $session, 'schema.get'), 'locales'))->toBe($locales)
        ->and($update([]))->toBe(['locales' => 'invalid'])
        ->and($update(['ca', 'en']))->toBe(['locales' => 'invalid'])
        ->and($update([$locales[0], $locales[0]]))->toBe(['locales' => 'invalid'])
        ->and($update([$locales[1], $locales[0]]))->toBe(['locales' => 'invalid'])
        ->and($update([['code' => 'CA', 'name' => 'Català', 'status' => 'public']]))->toBe(['locales' => 'invalid'])
        ->and($update([['code' => 'ca', 'name' => ' ', 'status' => 'public']]))->toBe(['locales' => 'invalid'])
        ->and($update([['code' => 'ca', 'name' => str_repeat('a', 51), 'status' => 'public']]))->toBe(['locales' => 'invalid'])
        ->and($update([['code' => 'ca', 'name' => "Català\nde veritat", 'status' => 'public']]))->toBe(['locales' => 'invalid'])
        ->and($update([['code' => 'ca', 'name' => 'Català', 'status' => 'draft']]))->toBe(['locales' => 'invalid']);
});

it('arranges fields in tabs and groups', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'page', 'kind' => 'collection', 'label' => 'Pages']);
    $title = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title']);
    $body = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'body', 'type' => 'longText', 'label' => 'Body']);
    $seo = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'seo', 'type' => 'text', 'label' => 'SEO title']);

    $updated = operation($paths, $session, 'models.update', ['id' => $model, 'layout' => [
        $title,
        ['kind' => 'group', 'label' => 'SEO', 'collapsed' => true, 'items' => [$seo]],
        ['kind' => 'tab', 'label' => 'Content', 'items' => [$body]],
    ]]);
    $group = json($updated, 'model.layout.1.id');
    $tab = json($updated, 'model.layout.2.id');

    expect($updated->getStatusCode())->toBe(200)
        ->and($group)->toMatch('/^s_[a-z0-9]{12}$/')
        ->and($tab)->toMatch('/^s_[a-z0-9]{12}$/')
        ->and(array_column((array) json($updated, 'model.fields'), 'apiKey'))->toBe(['title', 'seo', 'body']);

    $intro = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'section' => $tab, 'position' => 0, 'apiKey' => 'intro', 'type' => 'text', 'label' => 'Intro']);
    $keywords = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'section' => $group, 'apiKey' => 'keywords', 'type' => 'text', 'label' => 'Keywords']);
    $slug = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'position' => 99, 'apiKey' => 'slug', 'type' => 'text', 'label' => 'Slug']);
    $layout = json(operation($paths, $session, 'schema.get'), 'models.0.layout');

    expect($layout)->toBe([
        $title,
        ['id' => $group, 'kind' => 'group', 'label' => 'SEO', 'collapsed' => true, 'items' => [$seo, $keywords]],
        $slug,
        ['id' => $tab, 'kind' => 'tab', 'label' => 'Content', 'items' => [$intro, $body]],
    ])
        ->and(json(operation($paths, $session, 'fields.create', ['modelId' => $model, 'section' => 's_missing00000', 'apiKey' => 'other', 'type' => 'text', 'label' => 'Other']), 'errors'))->toBe(['section' => 'invalid'])
        ->and(json(operation($paths, $session, 'fields.reorder', ['modelId' => $model, 'ids' => [$body, $title, $seo, $intro, $keywords, $slug]]), 'errors'))->toBe(['ids' => 'has_layout']);

    operation($paths, $session, 'fields.delete', ['modelId' => $model, 'id' => $seo]);
    expect(json(operation($paths, $session, 'schema.get'), 'models.0.layout.1.items'))->toBe([$keywords]);

    $flat = operation($paths, $session, 'models.update', ['id' => $model, 'layout' => [$body, $title, $intro, $keywords, $slug]]);
    expect(json($flat, 'model.layout'))->toBeNull()
        ->and(array_column((array) json($flat, 'model.fields'), 'apiKey'))->toBe(['body', 'title', 'intro', 'keywords', 'slug'])
        ->and(operation($paths, $session, 'fields.reorder', ['modelId' => $model, 'ids' => [$title, $body, $intro, $keywords, $slug]])->getStatusCode())->toBe(200);
});

it('explains why a layout is refused', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'page', 'kind' => 'collection', 'label' => 'Pages']);
    $title = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title']);
    createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'body', 'type' => 'longText', 'label' => 'Body']);

    $response = operation($paths, $session, 'models.update', ['id' => $model, 'layout' => [['kind' => 'tab', 'label' => 'Main', 'items' => [$title]]]]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['layout' => 'missing_field']);
});

it('names records after a title field', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'person', 'kind' => 'collection', 'label' => 'People']);
    $age = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'age', 'type' => 'number', 'label' => 'Age']);
    $email = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'email', 'type' => 'email', 'label' => 'Email']);
    $title = static fn(): mixed => json(operation($paths, $session, 'schema.get'), 'models.0.titleField');

    expect(json(operation($paths, $session, 'models.update', ['id' => $model, 'titleField' => $age]), 'errors'))->toBe(['titleField' => 'invalid'])
        ->and(json(operation($paths, $session, 'models.update', ['id' => $model, 'titleField' => 'f_missing00000']), 'errors'))->toBe(['titleField' => 'unknown_field'])
        ->and(operation($paths, $session, 'models.update', ['id' => $model, 'titleField' => $email])->getStatusCode())->toBe(200)
        ->and($title())->toBe($email);

    operation($paths, $session, 'models.update', ['id' => $model, 'titleField' => null]);
    expect($title())->toBeNull();

    operation($paths, $session, 'models.update', ['id' => $model, 'titleField' => $email]);
    operation($paths, $session, 'fields.delete', ['modelId' => $model, 'id' => $email]);
    expect($title())->toBeNull();
});

it('chooses the columns of the record list and forgets deleted fields', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'person', 'kind' => 'collection', 'label' => 'People']);
    $name = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'name', 'type' => 'text', 'label' => 'Name']);
    $age = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'age', 'type' => 'number', 'label' => 'Age']);
    $bio = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'bio', 'type' => 'longText', 'label' => 'Bio']);
    $columns = static fn(): mixed => json(operation($paths, $session, 'schema.get'), 'models.0.listColumns');
    $update = static fn(mixed $listColumns): mixed => json(operation($paths, $session, 'models.update', ['id' => $model, 'listColumns' => $listColumns]), 'errors');

    expect($columns())->toBeNull()
        ->and($update(['fields' => [$age, $name], 'status' => false]))->toBeNull()
        ->and($columns())->toBe(['fields' => [$age, $name], 'languages' => true, 'status' => false, 'updated' => true])
        ->and((string) file_get_contents($paths->schema('models/person.json')))->toContain('"listColumns": {')
        ->and($update(['fields' => [$bio, 'f_missing00000', $age, $age]]))->toBe([
            'listColumns.fields.0' => 'invalid',
            'listColumns.fields.1' => 'unknown_field',
            'listColumns.fields.3' => 'duplicate',
        ])
        ->and($update(['fields' => 'age', 'updated' => 'no', 'width' => 2]))->toBe([
            'listColumns.fields' => 'invalid',
            'listColumns.updated' => 'invalid',
            'listColumns.width' => 'unknown',
        ])
        ->and($update([$age]))->toBe(['listColumns' => 'invalid']);

    operation($paths, $session, 'fields.delete', ['modelId' => $model, 'id' => $age]);
    expect($columns())->toBe(['fields' => [$name], 'languages' => true, 'status' => false, 'updated' => true]);

    operation($paths, $session, 'models.update', ['id' => $model, 'listColumns' => null]);
    expect($columns())->toBeNull()
        ->and((string) file_get_contents($paths->schema('models/person.json')))->not->toContain('listColumns');
});

it('lets relation fields be list columns, but not an order', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'person', 'kind' => 'collection', 'label' => 'People']);
    $name = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'name', 'type' => 'text', 'label' => 'Name']);
    $boss = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'boss', 'type' => 'relation', 'label' => 'Boss', 'settings' => ['models' => [$model]]]);
    $friends = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'friends', 'type' => 'relations', 'label' => 'Friends', 'settings' => ['models' => [$model]]]);
    $update = static fn(string $key, mixed $value): mixed => json(operation($paths, $session, 'models.update', ['id' => $model, $key => $value]), 'errors');

    expect($update('listColumns', ['fields' => [$friends, $name, $boss]]))->toBeNull()
        ->and(json(operation($paths, $session, 'schema.get'), 'models.0.listColumns.fields'))->toBe([$friends, $name, $boss])
        ->and($update('defaultOrder', ['by' => $boss, 'direction' => 'asc']))->toBe(['defaultOrder.by' => 'invalid'])
        ->and($update('defaultOrder', ['by' => $name, 'direction' => 'asc']))->toBeNull();
});

it('saves validations and presentation with a field', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);

    $created = operation($paths, $session, 'fields.create', [
        'modelId' => $model,
        'apiKey' => 'slug',
        'type' => 'text',
        'label' => 'Slug',
        'validations' => ['pattern' => ['regex' => '^[a-z0-9-]+$', 'description' => 'Lowercase, digits and hyphens'], 'unique' => true],
        'presentation' => ['placeholder' => 'my-post', 'width' => 50],
    ]);
    $refused = operation($paths, $session, 'fields.create', [
        'modelId' => $model,
        'apiKey' => 'flag',
        'type' => 'boolean',
        'label' => 'Flag',
        'validations' => ['unique' => true],
        'presentation' => ['editor' => 'radios'],
    ]);

    expect(json($created, 'field.validations'))->toBe(['unique' => true, 'pattern' => ['regex' => '^[a-z0-9-]+$', 'description' => 'Lowercase, digits and hyphens']])
        ->and(json($created, 'field.presentation'))->toBe(['help' => '', 'placeholder' => 'my-post', 'editor' => 'input', 'width' => 50])
        ->and(json($refused, 'errors'))->toBe(['validations.unique' => 'unsupported', 'presentation.editor' => 'invalid']);
});

it('never makes a yes or no required, and starts new records at no', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);
    $field = ['modelId' => $model, 'apiKey' => 'featured', 'type' => 'boolean', 'label' => 'Featured'];

    $refused = operation($paths, $session, 'fields.create', ['required' => true] + $field);
    $created = operation($paths, $session, 'fields.create', $field);
    $updated = operation($paths, $session, 'fields.update', ['modelId' => $model, 'id' => json($created, 'field.id'), 'required' => true]);
    $record = operation($paths, $session, 'records.create', ['modelId' => $model, 'values' => []]);

    expect(json($refused, 'errors'))->toBe(['required' => 'unsupported'])
        ->and(json($created, 'field.required'))->toBeFalse()
        ->and(json($created, 'field.default'))->toBeNull()
        ->and(json($updated, 'errors'))->toBe(['required' => 'unsupported'])
        ->and(json($record, 'record.draft'))->toBe(['featured' => false]);
});

it('shows a prefix before slugs only, never in values', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'product', 'kind' => 'collection', 'label' => 'Products']);
    $create = static fn(string $apiKey, string $type, array $presentation): Symfony\Component\HttpFoundation\Response => operation($paths, $session, 'fields.create', [
        'modelId' => $model, 'apiKey' => $apiKey, 'type' => $type, 'label' => ucfirst($apiKey), 'presentation' => $presentation,
    ]);

    $slug = $create('slug', 'slug', ['prefix' => ' products/ ']);
    $plain = $create('handle', 'slug', []);

    expect(json($slug, 'field.presentation.prefix'))->toBe('products/')
        ->and(json($plain, 'field.presentation'))->toBe(['help' => '', 'placeholder' => '', 'editor' => 'input', 'width' => 100])
        ->and(json($create('title', 'text', ['prefix' => 'a/']), 'errors'))->toBe(['presentation.prefix' => 'unknown'])
        ->and(json($create('code', 'slug', ['prefix' => str_repeat('a', 61)]), 'errors'))->toBe(['presentation.prefix' => 'too_long'])
        ->and(json($create('path', 'slug', ['prefix' => 4]), 'errors'))->toBe(['presentation.prefix' => 'invalid'])
        ->and((string) file_get_contents($paths->schema('models/product.json')))->toContain('"prefix": "products/"');
});

it('accepts only the current field form through the API', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);
    $title = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title']);

    expect(json(operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'body', 'type' => 'text', 'label' => 'Body', 'help' => 'Old place']), 'errors'))->toBe(['help' => 'unknown'])
        ->and(json(operation($paths, $session, 'fields.update', ['modelId' => $model, 'id' => $title, 'settings' => ['maxLength' => 80]]), 'errors'))->toBe(['settings.maxLength' => 'unknown'])
        ->and(json(operation($paths, $session, 'models.update', ['id' => $model, 'layout' => null]), 'errors'))->toBe(['layout' => 'invalid']);
});

it('makes slugs from a text field of the same model and forgets a deleted source', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);
    $title = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title']);
    $body = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'body', 'type' => 'longText', 'label' => 'Body']);

    foreach (['f_missing00000', $body] as $source) {
        $refused = operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'settings' => ['source' => $source]]);

        expect($refused->getStatusCode())->toBe(422)
            ->and(json($refused, 'errors'))->toBe(['settings.source' => 'invalid_reference']);
    }

    $slug = createdSchemaId($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'settings' => ['source' => $title]]);
    expect(json(operation($paths, $session, 'schema.get'), 'models.0.fields.2.settings'))->toBe(['source' => $title]);

    operation($paths, $session, 'fields.delete', ['modelId' => $model, 'id' => $title]);
    $schema = operation($paths, $session, 'schema.get');

    expect(json($schema, 'models.0.fields.1.id'))->toBe($slug)
        ->and(json($schema, 'models.0.fields.1.settings'))->toBe([])
        ->and((string) file_get_contents($paths->schema('models/news.json')))->toContain('"settings": {}');
});

it('keeps the format of a long text and chooses its editor by format', function (): void {
    [$paths, $session] = developerSession();
    $model = createdSchemaId($paths, $session, 'models.create', ['apiKey' => 'news', 'kind' => 'collection', 'label' => 'News']);
    $created = operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'body', 'type' => 'longText', 'label' => 'Body', 'settings' => ['format' => 'html', 'toolbar' => ['bold', 'link']]]);
    $body = json($created, 'field.id');

    expect(json($created, 'field.presentation.editor'))->toBe('wysiwyg')
        ->and(json($created, 'field.settings'))->toBe(['format' => 'html', 'toolbar' => ['bold', 'link']]);

    $wrongEditor = operation($paths, $session, 'fields.create', ['modelId' => $model, 'apiKey' => 'notes', 'type' => 'longText', 'label' => 'Notes', 'settings' => ['format' => 'markdown'], 'presentation' => ['editor' => 'textarea']]);
    expect(json($wrongEditor, 'errors'))->toBe(['presentation.editor' => 'invalid']);

    $toolbar = operation($paths, $session, 'fields.update', ['modelId' => $model, 'id' => $body, 'settings' => ['format' => 'html', 'toolbar' => ['italic']]]);
    expect(json($toolbar, 'field.settings.toolbar'))->toBe(['italic']);

    $format = operation($paths, $session, 'fields.update', ['modelId' => $model, 'id' => $body, 'settings' => ['format' => 'markdown']]);
    expect($format->getStatusCode())->toBe(422)
        ->and(json($format, 'errors'))->toBe(['settings.format' => 'fixed']);
});

it('refuses new names that records already use, or that Windows takes for devices, and keeps those schema files have', function (): void {
    $content = ContentFixture::create();
    $add = static fn(string $apiKey): mixed => json(operation($content->paths, $content->session, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => $apiKey, 'type' => 'text', 'label' => 'Field']), 'errors');
    $rename = static fn(string $apiKey): mixed => json(operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $content->fields['body'], 'apiKey' => $apiKey]), 'errors');

    foreach (['createdAt', 'updatedAt', 'publishedAt', 'firstPublishedAt', 'position', 'meta'] as $name) {
        expect($add($name))->toBe(['apiKey' => 'reserved'])
            ->and($rename($name))->toBe(['apiKey' => 'reserved']);
    }

    foreach (['con', 'prn', 'aux', 'nul', 'com1', 'lpt9'] as $name) {
        expect(json(operation($content->paths, $content->session, 'models.create', ['apiKey' => $name, 'kind' => 'collection', 'label' => 'Model']), 'errors'))->toBe(['apiKey' => 'reserved'])
            ->and(json(operation($content->paths, $content->session, 'models.update', ['id' => $content->newsModel, 'apiKey' => $name]), 'errors'))->toBe(['apiKey' => 'reserved']);
    }

    expect($add('console'))->toBeNull();

    // A schema file from before keeps its name through other changes.
    $reader = testContainer($content->paths)->schemaReader();
    expect($reader->field(['id' => 'f_position0000', 'apiKey' => 'position', 'type' => 'text', 'label' => 'Position'])->apiKey)->toBe('position');
});
