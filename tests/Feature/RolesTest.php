<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\RoleLanguagesPackage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Creates a custom role as the fixture's admin and returns its ID. Limiting
 * it to `$locales` needs a check of the languages, which Pro registers: a
 * test package stands in for it while the role is created.
 *
 * @param  list<string>  $permissions
 * @param  array<string, list<string>>|null  $models  actions by model ID; null for every model
 * @param  list<string>|null  $locales
 */
function customRole(ContentFixture $content, string $name, array $permissions, ?array $models = null, ?array $locales = null): string
{
    $scope = [
        'models' => $models === null ? null : array_map(
            static fn(string $modelId, array $actions): array => ['modelId' => $modelId, 'actions' => $actions],
            array_keys($models),
            array_values($models),
        ),
        'locales' => $locales,
    ];
    $packages = testPackages();
    testPackages($locales === null ? $packages : [...$packages, new RoleLanguagesPackage()]);

    try {
        $response = operation($content->paths, $content->session, 'roles.create', ['name' => $name, 'permissions' => $permissions, 'scope' => $scope]);
    } finally {
        testPackages($packages);
    }

    $id = json($response, 'role.id');

    return is_string($id) ? $id : throw new LogicException('roles.create failed: ' . $response->getContent());
}

/**
 * Adds a person with the role `$role` and returns their session.
 */
function sessionWithRole(ContentFixture $content, string $role, string $email = 'grace@example.com'): string
{
    createUser($content->paths, $role, $email);

    return signIn($content->paths, $email);
}

/**
 * Runs an operation as the actor behind `$credentials`.
 *
 * @param  array<mixed>  $input
 */
function actAs(ContentFixture $content, string $credentials, string $name, array $input = []): Response
{
    return operation($content->paths, $credentials, $name, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
}

it('creates, lists, changes, and deletes custom roles', function (): void {
    $content = ContentFixture::create();
    // Limiting a role's languages needs a check of them, which Pro registers.
    testPackages([new RoleLanguagesPackage()]);

    $created = actAs($content, $content->session, 'roles.create', [
        'name' => 'Translators',
        'description' => 'English copy',
        'permissions' => ['content.manage'],
        'scope' => ['models' => [['modelId' => $content->newsModel, 'actions' => ['edit']]], 'locales' => ['en']],
    ]);
    $id = jsonText($created, 'role.id');

    expect($created->getStatusCode())->toBe(200)
        ->and(json($created, 'role'))->toMatchArray([
            'name' => 'Translators',
            'description' => 'English copy',
            'builtIn' => false,
            'permissions' => ['content.manage'],
            'scope' => ['models' => [['modelId' => $content->newsModel, 'actions' => ['read', 'edit']]], 'locales' => ['en'], 'forms' => null],
            'grantable' => true,
        ]);

    $roles = (array) json(actAs($content, $content->session, 'roles.list'), 'roles');

    expect(array_column($roles, 'id'))->toBe(['admin', 'developer', 'editor', $id])
        ->and($roles[0])->toMatchArray(['name' => 'Admin', 'builtIn' => true, 'people' => 1, 'tokens' => 0, 'scope' => ['models' => null, 'locales' => null, 'forms' => null]])
        ->and($roles[3])->toMatchArray(['people' => 0, 'tokens' => 0]);

    $updated = actAs($content, $content->session, 'roles.update', ['id' => $id, 'name' => 'Writers', 'permissions' => ['content.manage', 'project.note'], 'scope' => ['models' => null, 'locales' => null]]);

    expect(json($updated, 'role'))->toMatchArray(['name' => 'Writers', 'description' => '', 'permissions' => ['content.manage', 'project.note'], 'scope' => ['models' => null, 'locales' => null, 'forms' => null]])
        ->and(json(actAs($content, $content->session, 'roles.delete', ['id' => $id]), 'deleted'))->toBe($id)
        ->and(actAs($content, $content->session, 'roles.delete', ['id' => $id])->getStatusCode())->toBe(404)
        ->and(actAs($content, $content->session, 'roles.delete', ['id' => '019a8b7c-0000-7000-8000-000000000000'])->getStatusCode())->toBe(404);
});

it('checks the names, permissions, and scope of custom roles', function (): void {
    $content = ContentFixture::create();
    customRole($content, 'Reviewers', ['content.manage']);
    $create = static fn(array $input): mixed => json(actAs($content, $content->session, 'roles.create', $input + ['name' => 'Role', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'errors');

    expect($create(['name' => 'editor']))->toBe(['name' => 'taken'])
        ->and($create(['name' => 'REVIEWERS']))->toBe(['name' => 'taken'])
        ->and($create(['name' => ' ', 'permissions' => ['users.manage']]))->toBe(['name' => 'required', 'permissions' => 'reserved'])
        ->and($create(['permissions' => ['project.manage']]))->toBe(['permissions' => 'reserved'])
        ->and($create(['permissions' => ['content.manage', 'nope']]))->toBe(['permissions' => 'invalid'])
        ->and($create(['scope' => null]))->toBe(['scope' => 'required'])
        ->and($create(['scope' => ['models' => [], 'locales' => []]]))->toBe(['scope.models' => 'required', 'scope.locales' => 'required'])
        ->and($create(['scope' => ['models' => [['modelId' => $content->newsModel, 'actions' => ['fly']]], 'locales' => ['EN']]]))->toBe(['scope.models' => 'invalid', 'scope.locales' => 'invalid'])
        ->and($create(['scope' => ['models' => [['modelId' => 'm_000000000000', 'actions' => ['read']]], 'locales' => null]]))->toBe(['scope.models' => 'unknown'])
        ->and(json(actAs($content, $content->session, 'roles.create', ['name' => 'Agents', 'permissions' => ['tokens.manage']]), 'role.scope'))->toBe(['models' => null, 'locales' => null, 'forms' => null]);
});

it('grants AI to the built-in roles that edit content, and to a custom role that asks for it', function (): void {
    $content = ContentFixture::create();
    $roles = (array) json(actAs($content, $content->session, 'roles.list'), 'roles');
    $permissions = array_column($roles, 'permissions', 'id');
    $created = actAs($content, $content->session, 'roles.create', ['name' => 'Writers', 'permissions' => ['ai.use']]);

    expect($permissions['admin'] ?? [])->toContain('ai.use')
        ->and($permissions['developer'] ?? [])->toContain('ai.use')
        ->and($permissions['editor'] ?? [])->toContain('ai.use')
        ->and(json($created, 'role.permissions'))->toBe(['ai.use']);
});

it('limits roles to some languages only with a check of them, and otherwise keeps or lifts their limit', function (): void {
    $content = ContentFixture::create();
    $limited = customRole($content, 'Translators', ['content.manage'], locales: ['en', 'ca']);
    $update = static fn(?array $locales): Response => actAs($content, $content->session, 'roles.update', ['id' => $limited, 'name' => 'Translators', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => $locales]]);
    $create = static fn(?array $locales): Response => actAs($content, $content->session, 'roles.create', ['name' => 'Role', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => $locales]]);

    expect(json(actAs($content, $content->session, 'roles.list'), 'languagesEditable'))->toBeFalse()
        ->and(json($create(['en']), 'errors'))->toBe(['scope.locales' => 'pro_required'])
        ->and(json($update(['en']), 'errors'))->toBe(['scope.locales' => 'pro_required'])
        ->and(json($update(['ca', 'en']), 'role.scope.locales'))->toBe(['ca', 'en'])
        ->and(json($update(null), 'role.scope.locales'))->toBeNull()
        ->and(json($update(['ca']), 'errors'))->toBe(['scope.locales' => 'pro_required']);

    testPackages([new RoleLanguagesPackage('too_many')]);

    expect(json(actAs($content, $content->session, 'roles.list'), 'languagesEditable'))->toBeTrue()
        ->and(json($create(['en']), 'errors'))->toBe(['scope.locales' => 'too_many'])
        ->and(json($update(['en']), 'errors'))->toBe(['scope.locales' => 'too_many']);

    testPackages([new RoleLanguagesPackage()]);

    expect(json($update(['en']), 'role.scope.locales'))->toBe(['en'])
        ->and(json($create(null), 'role.scope.locales'))->toBeNull();
});

it('keeps a limited role\'s languages without the ones the project no longer has', function (): void {
    $content = ContentFixture::create();
    $role = customRole($content, 'Translators', ['content.manage'], locales: ['en', 'es']);
    actAs($content, $content->session, 'locales.update', ['locales' => [
        ['code' => 'ca', 'name' => 'Català', 'status' => 'public'],
        ['code' => 'en', 'name' => 'English', 'status' => 'public'],
    ]]);

    expect(json(actAs($content, $content->session, 'roles.update', ['id' => $role, 'name' => 'Translators', 'permissions' => ['content.manage'], 'scope' => ['models' => null, 'locales' => ['en']]]), 'role.scope.locales'))->toBe(['en']);
});

it('refuses to delete a role that people or API tokens use', function (): void {
    $content = ContentFixture::create();
    $used = customRole($content, 'Used by people', ['content.manage']);
    $tokens = customRole($content, 'Used by tokens', ['content.manage']);
    createUser($content->paths, $used, 'grace@example.com');
    actAs($content, $content->session, 'tokens.create', ['name' => 'Agent', 'role' => $tokens]);

    expect(json(actAs($content, $content->session, 'roles.delete', ['id' => $used]), 'reason'))->toBe('in_use')
        ->and(json(actAs($content, $content->session, 'roles.delete', ['id' => $tokens]), 'reason'))->toBe('in_use')
        ->and(json(actAs($content, $content->session, 'roles.list'), 'roles.3'))->toMatchArray(['name' => 'Used by people', 'people' => 1])
        ->and(json(actAs($content, $content->session, 'roles.list'), 'roles.4'))->toMatchArray(['name' => 'Used by tokens', 'tokens' => 1]);
});

it('drops models and languages the project no longer has from scopes', function (): void {
    $content = ContentFixture::create();
    $model = jsonText(actAs($content, $content->session, 'models.create', ['apiKey' => 'event', 'kind' => 'collection', 'label' => 'Events']), 'model.id');
    customRole($content, 'Events', ['content.manage'], [$model => ['read'], $content->newsModel => ['read']], ['en', 'es']);

    actAs($content, $content->session, 'models.delete', ['id' => $model]);
    actAs($content, $content->session, 'locales.update', ['locales' => [
        ['code' => 'ca', 'name' => 'Català', 'status' => 'public'],
        ['code' => 'en', 'name' => 'English', 'status' => 'public'],
    ]]);

    expect(json(actAs($content, $content->session, 'roles.list'), 'roles.3.scope'))
        ->toBe(['models' => [['modelId' => $content->newsModel, 'actions' => ['read']]], 'locales' => ['en'], 'forms' => null]);
});

it('limits every record operation to the models and actions of the role', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $home = $content->record($content->pageModel, ['heading' => ['ca' => 'Inici']]);
    $role = customRole($content, 'Readers', ['content.manage'], [$content->newsModel => ['read'], $content->categoryModel => ['create', 'edit', 'publish', 'delete']]);
    $session = sessionWithRole($content, $role);
    $code = static fn(string $name, array $input): int => actAs($content, $session, $name, $input)->getStatusCode();

    expect($code('records.list', ['modelId' => $content->newsModel]))->toBe(200)
        ->and($code('records.list', ['modelId' => $content->pageModel]))->toBe(403)
        ->and($code('records.list', ['modelId' => $content->pageModel, 'search' => 'Inici']))->toBe(403)
        ->and($code('records.get', ['id' => $news]))->toBe(200)
        ->and($code('records.get', ['id' => $home]))->toBe(404)
        ->and($code('records.create', ['modelId' => $content->newsModel, 'values' => []]))->toBe(403)
        ->and($code('records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['title' => ['en' => 'Hi']]]))->toBe(403)
        ->and($code('records.addLocale', ['id' => $news, 'version' => versionOf($content->paths, $news), 'locale' => 'es']))->toBe(403)
        ->and($code('records.removeLocale', ['id' => $news, 'version' => versionOf($content->paths, $news), 'locale' => 'en']))->toBe(403)
        ->and($code('records.duplicate', ['id' => $news]))->toBe(403)
        ->and($code('records.duplicate', ['id' => $home]))->toBe(404)
        ->and($code('records.duplicate', ['id' => $category]))->toBe(200)
        ->and($code('records.publish', ['id' => $news]))->toBe(403)
        ->and($code('records.unpublish', ['id' => $news]))->toBe(403)
        ->and($code('records.delete', ['id' => $news]))->toBe(403)
        ->and($code('records.links', ['id' => $home]))->toBe(404)
        ->and(json(actAs($content, $session, 'records.delete', ['id' => $news]), 'reason'))->toBe('forbidden');

    $created = jsonText(actAs($content, $session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Sport']]), 'record.id');

    expect($code('records.update', ['id' => $category, 'version' => versionOf($content->paths, $category), 'values' => ['name' => 'Technology']]))->toBe(200)
        ->and($code('records.unpublish', ['id' => $category]))->toBe(200)
        ->and($code('records.publish', ['id' => $category]))->toBe(200)
        ->and($code('records.delete', ['id' => $created]))->toBe(200)
        ->and(array_column((array) json(actAs($content, $content->session, 'operations.list', ['limit' => 20]), 'entries'), 'error'))->toContain('forbidden');
});

it('copies a record without the languages the project no longer has', function (): void {
    $content = ContentFixture::create();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'es' => 'Hola']], publish: false, locales: ['ca', 'es']);
    actAs($content, $content->session, 'locales.update', ['locales' => [
        ['code' => 'ca', 'name' => 'Català', 'status' => 'public'],
        ['code' => 'en', 'name' => 'English', 'status' => 'public'],
    ]]);
    $session = sessionWithRole($content, customRole($content, 'Catalan', ['content.manage'], [$content->newsModel => ['read', 'create']], ['ca']));

    $copy = actAs($content, $session, 'records.duplicate', ['id' => $news]);

    expect($copy->getStatusCode())->toBe(200, (string) $copy->getContent())
        ->and(json($copy, 'record.locales'))->toBe(['ca'])
        ->and(json($copy, 'record.draft'))->toBe(['title' => ['ca' => 'Hola'], 'featured' => false]);
});

it('saves and publishes in one step only with the publish action', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    $session = sessionWithRole($content, customRole($content, 'Writers', ['content.manage'], [$content->categoryModel => ['read', 'create', 'edit']]));
    $refused = actAs($content, $session, 'records.update', ['id' => $category, 'version' => versionOf($content->paths, $category), 'values' => ['name' => 'Technology'], 'publish' => true]);

    expect($refused->getStatusCode())->toBe(403)
        ->and(actAs($content, $session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Sport'], 'publish' => true])->getStatusCode())->toBe(403)
        ->and(json(actAs($content, $session, 'records.get', ['id' => $category]), 'record.draft.name'))->toBe('Tech')
        ->and(json(actAs($content, $session, 'records.update', ['id' => $category, 'version' => versionOf($content->paths, $category), 'values' => ['name' => 'Technology']]), 'record.status'))->toBe('changed');
});

it('lets a role that edits one language and publishes save and publish in one step', function (): void {
    $content = ContentFixture::create();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']], locales: ['ca', 'en']);
    $role = customRole($content, 'English editors', ['content.manage'], [$content->newsModel => ['read', 'edit', 'publish']], ['en']);
    $session = sessionWithRole($content, $role);

    $saved = actAs($content, $session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['title' => ['en' => 'Hi']], 'publish' => true]);
    $outside = actAs($content, $session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['title' => ['ca' => 'Adéu']], 'publish' => true]);

    expect(json($saved, 'record.status'))->toBe('published')
        ->and(json($saved, 'record.published.title'))->toBe(['ca' => 'Hola', 'en' => 'Hi'])
        ->and(json($outside, 'errors'))->toBe(['title.ca' => 'forbidden'])
        ->and(json(actAs($content, $session, 'records.get', ['id' => $news]), 'record.published.title.ca'))->toBe('Hola');
});

it('lets roles edit only the languages they may, and shared values only with every language', function (): void {
    $content = ContentFixture::create();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'price' => 5], publish: false, locales: ['ca', 'en']);
    $role = customRole($content, 'English', ['content.manage'], [$content->newsModel => ['create', 'edit']], ['en']);
    $session = sessionWithRole($content, $role);
    $update = static fn(array $values): Response => actAs($content, $session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => $values]);

    expect($update(['title' => ['ca' => 'Hola', 'en' => 'Hi there']])->getStatusCode())->toBe(200)
        ->and(json($update(['title' => ['ca' => 'Adéu', 'en' => 'Bye']]), 'errors'))->toBe(['title.ca' => 'forbidden'])
        ->and(json($update(['price' => 6, 'featured' => true]), 'errors'))->toBe(['price' => 'forbidden', 'featured' => 'forbidden'])
        ->and($update(['price' => 5])->getStatusCode())->toBe(200)
        ->and(json(actAs($content, $content->session, 'records.get', ['id' => $news]), 'record.draft.title'))->toBe(['ca' => 'Hola', 'en' => 'Hi there'])
        ->and(json(actAs($content, $session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Nou']]]), 'errors'))->toBe(['title.ca' => 'forbidden'])
        ->and(json(actAs($content, $session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['price' => 1]]), 'errors'))->toBe(['price' => 'forbidden'])
        ->and(actAs($content, $session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['en' => 'New']], 'locales' => ['en']])->getStatusCode())->toBe(200)
        // A copy is theirs to write, so it needs every language and value of the original.
        ->and(json(actAs($content, $session, 'records.duplicate', ['id' => $news]), 'errors'))->toBe(['locales.0' => 'forbidden'])
        ->and(json(actAs($content, $session, 'records.addLocale', ['id' => $news, 'version' => versionOf($content->paths, $news), 'locale' => 'es']), 'errors'))->toBe(['locale' => 'forbidden'])
        ->and(json(actAs($content, $session, 'records.removeLocale', ['id' => $news, 'version' => versionOf($content->paths, $news), 'locale' => 'ca']), 'errors'))->toBe(['locale' => 'forbidden'])
        ->and(actAs($content, $session, 'records.removeLocale', ['id' => $news, 'version' => versionOf($content->paths, $news), 'locale' => 'en'])->getStatusCode())->toBe(200)
        ->and(actAs($content, $session, 'records.addLocale', ['id' => $news, 'version' => versionOf($content->paths, $news), 'locale' => 'en', 'copyFrom' => 'ca'])->getStatusCode())->toBe(200);

    $everyLanguage = customRole($content, 'Every language', ['content.manage'], [$content->newsModel => ['edit']]);
    $other = sessionWithRole($content, $everyLanguage, 'linus@example.com');

    expect(actAs($content, $other, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['price' => 9, 'title' => ['ca' => 'Adéu']]])->getStatusCode())->toBe(200);
});

it('shows lists, links, and the dashboard only for readable models', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'category' => $category]);
    $role = customRole($content, 'Categories', ['content.manage'], [$content->categoryModel => ['read']]);
    $session = sessionWithRole($content, $role);

    $links = actAs($content, $session, 'records.links', ['id' => $category]);
    $dashboard = actAs($content, $session, 'dashboard.get');

    expect(json($links, 'total'))->toBe(0)
        ->and(json($links, 'links'))->toBe([])
        ->and(json(actAs($content, $content->session, 'records.links', ['id' => $category]), 'total'))->toBe(1)
        ->and(array_column((array) json($dashboard, 'models'), 'id'))->toBe([$content->categoryModel])
        ->and(array_column(array_column((array) json($dashboard, 'recent'), 'record'), 'id'))->toBe([$category])
        ->and(array_sum(array_column((array) json($dashboard, 'weeks'), 'created')))->toBe(1)
        ->and(json(actAs($content, $session, 'records.list', ['modelId' => $content->categoryModel, 'search' => 'tech']), 'total'))->toBe(1);
});

it('keeps API tokens within the access of the person who creates them', function (): void {
    $content = ContentFixture::create();
    $limited = customRole($content, 'News agents', ['content.manage', 'tokens.manage'], [$content->newsModel => ['read', 'edit']], ['en']);
    $narrower = customRole($content, 'News readers', ['content.manage'], [$content->newsModel => ['read']], ['en']);
    $session = sessionWithRole($content, $limited);
    $create = static fn(string $role): Response => actAs($content, $session, 'tokens.create', ['name' => 'Agent', 'role' => $role]);
    $roles = array_column((array) json(actAs($content, $session, 'roles.list'), 'roles'), 'grantable', 'id');

    expect(json($create('editor'), 'reason'))->toBe('role_too_high')
        ->and(json($create('019a8b7c-0000-7000-8000-000000000000'), 'errors'))->toBe(['role' => 'unknown'])
        ->and($create($limited)->getStatusCode())->toBe(200)
        ->and($create($narrower)->getStatusCode())->toBe(200)
        ->and($roles)->toBe(['admin' => false, 'developer' => false, 'editor' => false, $limited => true, $narrower => true]);
});

it('does not name the linked records of a model the role cannot read', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'category' => $category], publish: false);
    $role = customRole($content, 'News readers', ['content.manage'], [$content->newsModel => ['read']]);
    $session = sessionWithRole($content, $role);
    $linked = [$content->fields['category']];

    expect(json(actAs($content, $session, 'records.list', ['modelId' => $content->newsModel, 'linked' => $linked]), 'linkedTitles'))->toBe([$category => null])
        ->and(json(actAs($content, $content->session, 'records.list', ['modelId' => $content->newsModel, 'linked' => $linked]), 'linkedTitles'))->toBe([$category => 'Tech'])
        ->and(json(actAs($content, $session, 'records.list', ['modelId' => $content->newsModel, 'ids' => [$news]]), 'records.0.id'))->toBe($news);
});

it('limits tokens to their creator\'s current role', function (): void {
    $content = ContentFixture::create();
    $grace = createUser($content->paths, 'developer', 'grace@example.com');
    $token = jsonText(actAs($content, signIn($content->paths, 'grace@example.com'), 'tokens.create', ['name' => 'Agent', 'role' => 'developer']), 'secret');
    $role = customRole($content, 'Categories', ['content.manage'], [$content->categoryModel => ['read']], ['en']);

    expect(actAs($content, $token, 'records.list', ['modelId' => $content->newsModel])->getStatusCode())->toBe(200);

    actAs($content, $content->session, 'users.updateRole', ['id' => $grace->id, 'role' => $role]);
    $me = actAs($content, $token, 'me.get');

    expect(json($me, 'permissions'))->toBe(['content.manage'])
        ->and(json($me, 'scope'))->toBe(['models' => [['modelId' => $content->categoryModel, 'actions' => ['read']]], 'locales' => ['en'], 'forms' => null])
        ->and(json($me, 'role'))->toBe('developer')
        ->and(actAs($content, $token, 'records.list', ['modelId' => $content->newsModel])->getStatusCode())->toBe(403)
        ->and(actAs($content, $token, 'records.list', ['modelId' => $content->categoryModel])->getStatusCode())->toBe(200)
        ->and(actAs($content, $token, 'schema.status')->getStatusCode())->toBe(403);
});

it('leaves content tokens to roles with full content access', function (): void {
    $content = ContentFixture::create();
    $scoped = customRole($content, 'Scoped agents', ['content.manage', 'tokens.manage'], [$content->newsModel => ['read']]);
    $session = sessionWithRole($content, $scoped);
    $id = jsonText(actAs($content, $content->session, 'contentTokens.create', ['name' => 'Site']), 'token.id');

    expect(json(actAs($content, $session, 'contentTokens.create', ['name' => 'Site']), 'reason'))->toBe('forbidden')
        ->and(json(actAs($content, $session, 'contentTokens.list'), 'reason'))->toBe('forbidden')
        ->and(json(actAs($content, $session, 'contentTokens.revoke', ['id' => $id]), 'reason'))->toBe('forbidden');

    $languages = customRole($content, 'Some languages', ['content.manage', 'tokens.manage'], null, ['en']);

    expect(json(actAs($content, sessionWithRole($content, $languages, 'linus@example.com'), 'contentTokens.list'), 'reason'))->toBe('forbidden')
        ->and(actAs($content, sessionWithRole($content, 'developer', 'dev@example.com'), 'contentTokens.list')->getStatusCode())->toBe(200);
});

it('stops content tokens while their creator is deactivated', function (): void {
    $content = ContentFixture::create();
    $grace = createUser($content->paths, 'developer', 'grace@example.com');
    $secret = jsonText(actAs($content, signIn($content->paths, 'grace@example.com'), 'contentTokens.create', ['name' => 'Site']), 'secret');

    expect($content->get('/api/content/news', $secret)->getStatusCode())->toBe(200);

    actAs($content, $content->session, 'users.deactivate', ['id' => $grace->id]);

    expect($content->get('/api/content/news', $secret)->getStatusCode())->toBe(401);

    actAs($content, $content->session, 'users.reactivate', ['id' => $grace->id]);

    expect($content->get('/api/content/news', $secret)->getStatusCode())->toBe(200);
});

it('answers records of models the actor cannot read as missing, and never links to them', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    $linked = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'category' => $category], publish: false);
    $role = customRole($content, 'News', ['content.manage'], [$content->newsModel => ['create', 'edit', 'delete']]);
    $session = sessionWithRole($content, $role);
    $draft = jsonText(actAs($content, $content->session, 'records.get', ['id' => $linked]), 'record.draft.category');

    expect(actAs($content, $session, 'records.get', ['id' => $category])->getContent())
        ->toBe(actAs($content, $session, 'records.get', ['id' => '019a8b7c-0000-7000-8000-000000000000'])->getContent())
        ->and(actAs($content, $session, 'records.get', ['id' => $category])->getStatusCode())->toBe(404)
        ->and(actAs($content, $session, 'records.delete', ['id' => $category])->getStatusCode())->toBe(404)
        ->and(actAs($content, $session, 'records.update', ['id' => $category, 'version' => versionOf($content->paths, $category), 'values' => []])->getStatusCode())->toBe(404)
        ->and(json(actAs($content, $session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['category' => $category]]), 'errors'))->toBe(['category' => 'invalid_reference'])
        ->and(actAs($content, $session, 'records.update', ['id' => $linked, 'version' => versionOf($content->paths, $linked), 'values' => ['category' => $draft, 'title' => ['ca' => 'Adéu']]])->getStatusCode())->toBe(200);
});

it('refuses new records in languages the role cannot edit', function (): void {
    $content = ContentFixture::create();
    $role = customRole($content, 'English', ['content.manage'], [$content->newsModel => ['create']], ['en']);
    $session = sessionWithRole($content, $role);
    $create = static fn(mixed $locales): Response => actAs($content, $session, 'records.create', ['modelId' => $content->newsModel, 'values' => [], 'locales' => $locales]);

    expect(json($create(['en', 'ca']), 'errors'))->toBe(['locales.1' => 'forbidden'])
        ->and(json($create(null), 'errors'))->toBe(['locales' => 'forbidden'])
        ->and($create(['en'])->getStatusCode())->toBe(200);
});

it('does not count values of languages the record no longer has as the role\'s changes', function (): void {
    $content = ContentFixture::create();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello', 'es' => 'Hola']], publish: false);
    $content->localeStatuses(['en' => 'public']);
    actAs($content, $content->session, 'locales.update', ['locales' => [
        ['code' => 'ca', 'name' => 'Català', 'status' => 'public'],
        ['code' => 'en', 'name' => 'English', 'status' => 'public'],
    ]]);
    $role = customRole($content, 'English', ['content.manage'], [$content->newsModel => ['edit']], ['en']);

    expect(actAs($content, sessionWithRole($content, $role), 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['title' => ['en' => 'Hi']]])->getStatusCode())->toBe(200);
});

it('compares roles by the models and languages the project has', function (): void {
    $content = ContentFixture::create();
    $event = jsonText(actAs($content, $content->session, 'models.create', ['apiKey' => 'event', 'kind' => 'collection', 'label' => 'Events']), 'model.id');
    $creator = customRole($content, 'News agents', ['content.manage', 'tokens.manage'], [$content->newsModel => ['edit']]);
    $wider = customRole($content, 'News and events', ['content.manage'], [$content->newsModel => ['edit'], $event => ['read']]);
    $session = sessionWithRole($content, $creator);

    expect(json(actAs($content, $session, 'tokens.create', ['name' => 'Agent', 'role' => $wider]), 'reason'))->toBe('role_too_high');

    actAs($content, $content->session, 'models.delete', ['id' => $event]);
    $grantable = array_column((array) json(actAs($content, $session, 'roles.list'), 'roles'), 'grantable', 'id');

    expect($grantable[$wider] ?? null)->toBeTrue()
        ->and(actAs($content, $session, 'tokens.create', ['name' => 'Agent', 'role' => $wider])->getStatusCode())->toBe(200);
});

it('shows roles that do not reach every model only the log entries of the content they read', function (): void {
    $content = ContentFixture::create();
    $content->record($content->categoryModel, ['name' => 'Tech']);
    $content->record($content->newsModel, ['title' => ['ca' => 'Secret', 'en' => 'Secret']]);
    $role = customRole($content, 'Auditors', ['content.manage', 'operations.view'], [$content->categoryModel => ['read']], ['en']);
    $entries = (array) json(actAs($content, sessionWithRole($content, $role), 'operations.list', ['limit' => 100]), 'entries');
    $records = array_values(array_filter($entries, static fn(mixed $entry): bool => is_array($entry) && is_string($entry['operation'] ?? null) && str_starts_with($entry['operation'], 'records.')));
    $all = (array) json(actAs($content, $content->session, 'operations.list', ['limit' => 100]), 'entries');

    expect(count($records))->toBe(2)
        ->and(array_column($records, 'input'))->toBe([null, null])
        ->and(json_encode($entries))->not->toContain('Secret')
        ->and(json_encode($all))->toContain('Secret');
});

it('counts the links to samples only from the models a role reads', function (): void {
    $content = ContentFixture::create();
    $sample = jsonText(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Travel'], 'sample' => true]), 'record.id');
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'category' => $sample], publish: false);
    $role = customRole($content, 'Categories', ['schema.manage', 'content.manage'], [$content->categoryModel => ['read']]);

    expect(json(operation($content->paths, $content->session, 'samples.list'), 'models.0.linked'))->toBe(1)
        ->and(json(actAs($content, sessionWithRole($content, $role), 'samples.list'), 'models.0.linked'))->toBe(0)
        ->and(json(actAs($content, signIn($content->paths, 'grace@example.com'), 'samples.list'), 'linked'))->toBe(0);
});
