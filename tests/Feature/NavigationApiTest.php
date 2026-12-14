<?php

declare(strict_types=1);

use Croon\Config\Environment;
use Croon\Config\SchemaEditing;
use Croon\Container;
use Croon\Schema\CanonicalJson;
use Croon\Schema\Model;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * Adds a person with `$role` (a built-in role's name, or a custom role
 * with `$permissions` and read access to `$models`) and returns their
 * session.
 *
 * @param  list<string>  $permissions
 * @param  list<string>|null  $models  model IDs the custom role reads; null for every model
 */
function menuPerson(ContentFixture $content, string $email, ?Role $role, array $permissions = [], ?array $models = null): string
{
    if ($role === null) {
        $scope = ['models' => $models === null ? null : array_map(static fn(string $id): array => ['modelId' => $id, 'actions' => ['read']], $models), 'locales' => null];
        $created = operation($content->paths, $content->session, 'roles.create', ['name' => $email, 'permissions' => $permissions, 'scope' => $scope]);
        createUser($content->paths, jsonText($created, 'role.id'), $email);
    } else {
        createUser($content->paths, $role, $email);
    }

    return signIn($content->paths, $email);
}

/**
 * A menu for the content fixture: a Blog folder with News and a link,
 * restricted to `$folderRoles`, then Pages; it leaves out the media library
 * and Categories, which the schema adds.
 *
 * @param  list<string>  $folderRoles
 * @return array{items: list<array<string, mixed>>, hidden?: list<string>}
 */
function fixtureMenu(ContentFixture $content, array $folderRoles = []): array
{
    return ['items' => [
        ['kind' => 'folder', 'label' => 'Blog', 'icon' => 'newspaper', 'collapsed' => true, 'roles' => $folderRoles, 'items' => [
            ['kind' => 'model', 'model' => $content->newsModel],
            ['kind' => 'link', 'label' => 'Preview', 'url' => 'https://example.com/preview'],
        ]],
        ['kind' => 'model', 'model' => $content->pageModel],
    ]];
}

it('saves the menu, gives folders and links IDs, and serves it with the schema', function (): void {
    $content = ContentFixture::create();
    $hashBefore = json(operation($content->paths, $content->session, 'schema.get'), 'hash');

    $response = operation($content->paths, $content->session, 'navigation.update', fixtureMenu($content));
    $schema = operation($content->paths, $content->session, 'schema.get');

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'navigation.items.0'))->toBe(['kind' => 'media'])
        ->and(jsonText($response, 'navigation.items.1.id'))->toMatch('/^n_[a-z0-9]{12}$/')
        ->and(json($response, 'navigation.items.1.items.1.label'))->toBe('Preview')
        ->and(json($response, 'navigation.items.3'))->toBe(['kind' => 'model', 'model' => $content->categoryModel])
        ->and(json($schema, 'navigation'))->toBe(json($response, 'navigation'))
        ->and(json($schema, 'hash'))->not->toBe($hashBefore)
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeTrue()
        ->and((string) file_get_contents($content->paths->schema('project.json')))->toContain('"navigation"');
});

it('explains why a menu is refused', function (): void {
    $content = ContentFixture::create();
    $menu = fixtureMenu($content);
    $menu['items'][] = ['kind' => 'model', 'model' => $content->newsModel];
    $menu['items'][] = ['kind' => 'model', 'model' => 'm_gone00000000'];
    $menu['items'][] = ['kind' => 'folder', 'label' => 'Deep', 'items' => [['kind' => 'folder', 'label' => 'Deeper']]];
    $menu['items'][] = ['kind' => 'link', 'label' => 'Script', 'url' => 'javascript:alert(1)'];
    $menu['items'][0]['roles'] = ['editor', '6f1c2c3a-1111-4222-8333-444455556666'];

    $response = operation($content->paths, $content->session, 'navigation.update', $menu);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe([
            'items.0.roles.1' => 'unknown_role',
            'items.2.model' => 'duplicate',
            'items.3.model' => 'unknown_model',
            'items.4.items.0.kind' => 'too_deep',
            'items.5.url' => 'unsafe',
        ]);
});

it('gives a model or the media library a label of its own in the menu, trimmed', function (): void {
    $content = ContentFixture::create();
    $menu = fixtureMenu($content);
    $menu['items'][1] = ['kind' => 'model', 'model' => $content->pageModel, 'label' => '  Home page '];
    $menu['items'][] = ['kind' => 'media', 'label' => 'Images'];

    $response = operation($content->paths, $content->session, 'navigation.update', $menu);
    $schema = operation($content->paths, $content->session, 'schema.get');
    $models = json($schema, 'models');
    $home = array_values(array_filter(
        is_array($models) ? $models : [],
        static fn(mixed $model): bool => is_array($model) && ($model['id'] ?? null) === $content->pageModel,
    ))[0] ?? null;

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'navigation.items.1'))->toBe(['kind' => 'model', 'model' => $content->pageModel, 'label' => 'Home page'])
        ->and(json($response, 'navigation.items.2'))->toBe(['kind' => 'media', 'label' => 'Images'])
        ->and(json($schema, 'navigation.items.1.label'))->toBe('Home page')
        ->and(json(operation($content->paths, $content->session, 'navigation.get'), 'items'))->toContain(
            ['kind' => 'model', 'model' => $content->pageModel, 'label' => 'Home page'],
            ['kind' => 'media', 'label' => 'Images'],
        )
        ->and((string) file_get_contents($content->paths->schema('project.json')))->toContain('"label": "Home page"')
        // The model keeps its own label everywhere else.
        ->and(is_array($home) ? $home['label'] : null)->toBe('Home');

    // Without a label, the entry goes back to the model's.
    $menu['items'][1] = ['kind' => 'model', 'model' => $content->pageModel];
    operation($content->paths, $content->session, 'navigation.update', $menu);

    expect(json(operation($content->paths, $content->session, 'schema.get'), 'navigation.items.1'))
        ->toBe(['kind' => 'model', 'model' => $content->pageModel]);
});

it('gives a model or the media library an icon of its own, left out when it has none', function (): void {
    $content = ContentFixture::create();
    $hash = json(operation($content->paths, $content->session, 'schema.get'), 'hash');
    $menu = ['items' => [
        ['kind' => 'media', 'icon' => 'camera'],
        ['kind' => 'model', 'model' => $content->pageModel, 'icon' => 'house', 'label' => 'Home page'],
        ['kind' => 'model', 'model' => $content->newsModel],
        ['kind' => 'model', 'model' => $content->categoryModel],
    ]];

    $response = operation($content->paths, $content->session, 'navigation.update', $menu);

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'navigation.items.0'))->toBe(['kind' => 'media', 'icon' => 'camera'])
        ->and(json($response, 'navigation.items.1'))->toBe(['kind' => 'model', 'model' => $content->pageModel, 'label' => 'Home page', 'icon' => 'house'])
        ->and(json(operation($content->paths, $content->session, 'navigation.get'), 'items.1.icon'))->toBe('house')
        ->and(json(operation($content->paths, $content->session, 'schema.get'), 'navigation.items.0.icon'))->toBe('camera')
        ->and((string) file_get_contents($content->paths->schema('project.json')))->toContain('"icon": "house"');

    // Without icons or labels the menu is the default one again, and so is the hash.
    $menu['items'][0] = ['kind' => 'media'];
    $menu['items'][1] = ['kind' => 'model', 'model' => $content->pageModel];
    $menu['items'] = [$menu['items'][0], $menu['items'][3], $menu['items'][2], $menu['items'][1]];
    operation($content->paths, $content->session, 'navigation.update', $menu);

    expect(json(operation($content->paths, $content->session, 'schema.get'), 'hash'))->toBe($hash);
});

it('refuses an icon outside the set for a model or the media library', function (): void {
    $content = ContentFixture::create();
    $response = operation($content->paths, $content->session, 'navigation.update', ['items' => [
        ['kind' => 'media', 'icon' => 'not-an-icon'],
        ['kind' => 'model', 'model' => $content->pageModel, 'icon' => null],
    ]]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['items.0.icon' => 'invalid', 'items.1.icon' => 'invalid']);
});

it('refuses a menu label that is empty, too long, or not one line of text', function (): void {
    $content = ContentFixture::create();
    $menu = ['items' => [
        ['kind' => 'folder', 'label' => 'Blog', 'items' => [['kind' => 'model', 'model' => $content->newsModel, 'label' => '   ']]],
        ['kind' => 'model', 'model' => $content->pageModel, 'label' => str_repeat('a', 101)],
        ['kind' => 'media', 'label' => "Media\u{202E}"],
        ['kind' => 'model', 'model' => $content->categoryModel, 'label' => null],
    ]];

    $response = operation($content->paths, $content->session, 'navigation.update', $menu);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe([
            'items.0.items.0.label' => 'required',
            'items.1.label' => 'too_long',
            'items.2.label' => 'invalid',
            'items.3.label' => 'invalid',
        ]);
});

it('keeps a deleted role the menu already names, and shows it to nobody', function (): void {
    $content = ContentFixture::create();
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', ['name' => 'Bloggers', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    $menu = fixtureMenu($content, [$role]);
    operation($content->paths, $content->session, 'navigation.update', $menu);
    operation($content->paths, $content->session, 'roles.delete', ['id' => $role]);

    $saved = json(operation($content->paths, $content->session, 'schema.get'), 'navigation');
    $saved = is_array($saved) ? array_filter($saved, is_string(...), ARRAY_FILTER_USE_KEY) : [];

    expect(operation($content->paths, $content->session, 'navigation.update', $saved)->getStatusCode())->toBe(200)
        ->and(json(operation($content->paths, $content->session, 'navigation.get'), 'items'))->toBe([
            ['kind' => 'media'],
            ['kind' => 'model', 'model' => $content->pageModel],
            ['kind' => 'model', 'model' => $content->categoryModel],
        ]);
});

it('drops a deleted model from the menu', function (): void {
    $content = ContentFixture::create();
    $model = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'event', 'kind' => 'collection', 'label' => 'Events']), 'model.id');
    $menu = fixtureMenu($content);
    $menu['hidden'] = [$model];
    operation($content->paths, $content->session, 'navigation.update', $menu);

    expect(operation($content->paths, $content->session, 'models.delete', ['id' => $model])->getStatusCode())->toBe(200)
        ->and(json(operation($content->paths, $content->session, 'schema.get'), 'navigation.hidden'))->toBeNull()
        ->and((string) file_get_contents($content->paths->schema('project.json')))->not->toContain($model);
});

it('lets only those who manage the schema change the menu, while it is open', function (): void {
    $content = ContentFixture::create();
    $editor = menuPerson($content, 'grace@example.com', Role::Editor);

    expect(json(operation($content->paths, $editor, 'navigation.update', fixtureMenu($content)), 'reason'))->toBe('forbidden');

    $paths = TemporaryInstallation::create(installed: true, environment: Environment::Production, schemaEditing: SchemaEditing::Locked);
    createUser($paths, Role::Developer);
    $response = operation($paths, signIn($paths), 'navigation.update', ['items' => []]);

    expect($response->getStatusCode())->toBe(403)
        ->and(json($response, 'reason'))->toBe('schema_locked');
});

it('shows each person the menu of their role and content scope', function (): void {
    $content = ContentFixture::create();
    $menu = fixtureMenu($content, [Role::Developer->value]);
    $menu['hidden'] = [$content->categoryModel];
    operation($content->paths, $content->session, 'navigation.update', $menu);
    $developer = menuPerson($content, 'dev@example.com', Role::Developer);
    $reader = menuPerson($content, 'reader@example.com', null, ['content.manage'], [$content->newsModel]);
    $tokens = menuPerson($content, 'tokens@example.com', null, ['tokens.manage']);

    $blog = json(operation($content->paths, $developer, 'navigation.get'), 'items.1');

    // What sits in a folder for other roles is not in their menu, even a model they read.
    expect(body(operation($content->paths, $content->session, 'navigation.get')))->toBe([
        'items' => [['kind' => 'media'], ['kind' => 'model', 'model' => $content->pageModel]],
    ])
        ->and(is_array($blog) ? $blog['label'] : null)->toBe('Blog')
        ->and(is_array($blog) ? array_key_exists('roles', $blog) : null)->toBeFalse()
        ->and(body(operation($content->paths, $reader, 'navigation.get')))->toBe(['items' => [['kind' => 'media']]])
        ->and(body(operation($content->paths, $tokens, 'navigation.get')))->toBe(['items' => []]);

    // The menu arranges the sidebar only: the scope still decides what can be read.
    expect(operation($content->paths, $reader, 'records.list', ['modelId' => $content->newsModel])->getStatusCode())->toBe(200)
        ->and(operation($content->paths, $reader, 'records.list', ['modelId' => $content->pageModel])->getStatusCode())->toBe(403);
});

it('hides the media library from the menu without closing it', function (): void {
    $content = ContentFixture::create();
    $menu = fixtureMenu($content);
    $menu['hidden'] = ['media'];

    $response = operation($content->paths, $content->session, 'navigation.update', $menu);

    expect(json($response, 'navigation.hidden'))->toBe(['media'])
        ->and(json(operation($content->paths, $content->session, 'navigation.get'), 'items.0.label'))->toBe('Blog')
        ->and(operation($content->paths, $content->session, 'assets.list')->getStatusCode())->toBe(200);
});

it('lists the media library, then every readable model in the order they were made', function (): void {
    $content = ContentFixture::create();
    $items = [
        ['kind' => 'media'],
        ['kind' => 'model', 'model' => $content->categoryModel],
        ['kind' => 'model', 'model' => $content->newsModel],
        ['kind' => 'model', 'model' => $content->pageModel],
    ];

    expect(body(operation($content->paths, $content->session, 'navigation.get')))->toBe(['items' => $items])
        ->and(json(operation($content->paths, $content->session, 'schema.get'), 'navigation'))->toBe(['items' => $items]);
});

it('adds a new model at the end of the menu in the same operation', function (): void {
    $content = ContentFixture::create();
    operation($content->paths, $content->session, 'navigation.update', fixtureMenu($content));

    $model = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'aardvark', 'kind' => 'collection', 'label' => 'Aardvarks']), 'model.id');
    $items = json(operation($content->paths, $content->session, 'schema.get'), 'navigation.items');

    expect(is_array($items) ? end($items) : null)->toBe(['kind' => 'model', 'model' => $model])
        ->and((string) file_get_contents($content->paths->schema('project.json')))->toContain($model)
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeTrue();
});

it('stays in sync after reading a menu saved before the media library had an entry', function (): void {
    $content = ContentFixture::create();
    $container = new Container($content->paths);
    $file = $content->paths->schema('project.json');
    $project = json_decode((string) file_get_contents($file), true);
    // As the rules before: no media entry, and Categories and News left to "Other".
    $menu = ['items' => [['kind' => 'model', 'model' => $content->pageModel]]];
    file_put_contents($file, json_encode([...(is_array($project) ? $project : []), 'navigation' => $menu]));
    $schema = $container->schemaFiles()->load();
    $models = $schema->models();
    usort($models, static fn(Model $a, Model $b): int => strcmp($a->id, $b->id));
    $older = hash('sha256', CanonicalJson::encode(['locales' => $schema->locales, 'models' => $models, 'navigation' => $menu]));
    $container->schemaState()->markApplied($schema);

    expect(json(operation($content->paths, $content->session, 'schema.status'), 'hash'))->toBe($older)
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeTrue()
        ->and(json(operation($content->paths, $content->session, 'navigation.get'), 'items.0'))->toBe(['kind' => 'media']);

    operation($content->paths, $content->session, 'models.create', ['apiKey' => 'event', 'kind' => 'collection', 'label' => 'Events']);

    // The change saves the completed menu, and the installation stays in sync.
    expect(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeTrue()
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'hash'))->not->toBe($older)
        ->and((string) file_get_contents($file))->toContain('"kind": "media"');
});

it('hashes a schema without an arranged menu as before menus existed', function (): void {
    $content = ContentFixture::create();
    $file = $content->paths->schema('project.json');
    $project = json_decode((string) file_get_contents($file), true);
    $project = is_array($project) ? $project : [];
    unset($project['navigation']);
    file_put_contents($file, json_encode($project));
    $schema = (new Container($content->paths))->schemaFiles()->load();
    $models = $schema->models();
    usort($models, static fn(Model $a, Model $b): int => strcmp($a->id, $b->id));

    expect($schema->hash())->toBe(hash('sha256', CanonicalJson::encode(['locales' => $schema->locales, 'models' => $models])))
        ->and($schema->navigation->items[0]->id)->toBe('media');
});

it('gives the whole menu with the schema only to those who arrange it', function (): void {
    $content = ContentFixture::create();
    operation($content->paths, $content->session, 'navigation.update', fixtureMenu($content, [Role::Developer->value]));
    $editor = menuPerson($content, 'grace@example.com', Role::Editor);

    expect(json(operation($content->paths, $content->session, 'schema.get'), 'navigation.items.1.roles'))->toBe(['developer'])
        ->and(array_key_exists('navigation', body(operation($content->paths, $editor, 'schema.get'))))->toBeFalse()
        ->and(json(operation($content->paths, $editor, 'navigation.get'), 'items'))->toBe([
            ['kind' => 'media'],
            ['kind' => 'model', 'model' => $content->pageModel],
            ['kind' => 'model', 'model' => $content->categoryModel],
        ]);
});
