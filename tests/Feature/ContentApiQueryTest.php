<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\RoleLanguagesPackage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs in a new person whose custom role reads only these models, and
 * edits only these languages (every one with null), and returns their
 * session.
 *
 * @param  list<string>  $models  model IDs
 * @param  list<string>|null  $locales
 */
function queryReader(ContentFixture $content, array $models, ?array $locales = null): string
{
    $role = operation($content->paths, $content->session, 'roles.create', [
        'name' => 'Readers',
        'permissions' => ['content.manage'],
        'scope' => [
            'models' => array_map(static fn(string $id): array => ['modelId' => $id, 'actions' => ['read']], $models),
            'locales' => $locales,
        ],
    ]);
    createUser($content->paths, jsonText($role, 'role.id'), 'reader@example.com');

    return signIn($content->paths, 'reader@example.com');
}

/**
 * Runs `contentApi.query` for a model with a Content API query string.
 */
function queryContent(ContentFixture $content, string $model, string $query, ?string $session = null): Response
{
    return operation($content->paths, $session ?? $content->session, 'contentApi.query', ['model' => $model, 'query' => $query]);
}

it('answers what the Content API serves for the same query', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $content->record($content->newsModel, ['title' => ['ca' => 'Bé', 'en' => 'Good'], 'featured' => true, 'category' => $tech]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Alfa', 'en' => 'Alpha'], 'featured' => true]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Zeta', 'en' => 'Zeta'], 'featured' => false]);
    $query = 'filter[featured]=true&sort=title&locale=en&limit=10&include=category';

    $tried = queryContent($content, 'news', $query);
    $served = $content->get("/api/content/news?{$query}", $content->contentToken());

    expect($tried->getStatusCode())->toBe(200)
        ->and(body($tried))->toBe(body($served))
        ->and(array_column((array) json($tried, 'data'), 'title'))->toBe(['Alpha', 'Good'])
        ->and(json($tried, 'data.1.category.name'))->toBe('Tech')
        ->and(json($tried, 'meta'))->toBe(['total' => 2, 'limit' => 10, 'offset' => 0]);
});

it('answers the record of a singleton', function (): void {
    $content = ContentFixture::create();
    $content->record($content->pageModel, ['heading' => ['ca' => 'Benvinguts', 'en' => 'Welcome']]);

    $tried = queryContent($content, 'home', 'locale=en');

    expect($tried->getStatusCode())->toBe(200)
        ->and(json($tried, 'data.heading'))->toBe('Welcome')
        ->and(body($tried))->toBe(body($content->get('/api/content/home?locale=en')));
});

it('refuses invalid queries with the Content API problem', function (): void {
    $content = ContentFixture::create();
    $query = 'filter[body]=x&sort=nothing&limit=500';

    $tried = queryContent($content, 'news', $query);
    $served = $content->get("/api/content/news?{$query}", $content->contentToken());

    expect($tried->getStatusCode())->toBe(400)
        ->and($served->getStatusCode())->toBe(400)
        ->and(json($tried, 'errors'))->toBe(json($served, 'errors'))
        ->and(json($tried, 'errors'))->toBe(['filter.body' => 'invalid', 'sort' => 'invalid', 'limit' => 'invalid'])
        ->and(json($tried, 'detail'))->toBe(json($served, 'detail'));
});

it('validates its own input', function (): void {
    $content = ContentFixture::create();

    expect(json(operation($content->paths, $content->session, 'contentApi.query'), 'errors'))->toBe(['model' => 'required'])
        ->and(json(operation($content->paths, $content->session, 'contentApi.query', ['model' => 'news', 'query' => ['locale' => 'en']]), 'errors'))->toBe(['query' => 'invalid'])
        ->and(json(queryContent($content, 'news', str_repeat('a', 2001)), 'errors'))->toBe(['query' => 'too_long'])
        ->and(queryContent($content, 'nothing', '')->getStatusCode())->toBe(404)
        ->and(json(queryContent($content, 'nothing', ''), 'detail'))->toBe(json($content->get('/api/content/nothing'), 'detail'))
        ->and(json(queryContent($content, 'nothing', ''), 'detail'))->toBe('This content type does not exist.');
});

it('needs read access to the model, and leaves out included records of models the person cannot read', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'category' => $tech]);
    $reader = queryReader($content, [$content->newsModel]);

    $denied = queryContent($content, 'category', '', $reader);
    $allowed = queryContent($content, 'news', 'include=category', $reader);

    expect($denied->getStatusCode())->toBe(403)
        ->and(json($denied, 'reason'))->toBe('forbidden')
        ->and($allowed->getStatusCode())->toBe(200)
        ->and(json($allowed, 'data.0.title'))->toBe('Hola')
        ->and(json($allowed, 'data.0.category'))->toBeNull();
});

it('refuses languages the Content API does not serve without previews', function (): void {
    $content = ContentFixture::create();
    // Limiting a role's languages needs a check of them, which Pro registers.
    testPackages([new RoleLanguagesPackage()]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello', 'es' => 'Hola']]);
    $translator = queryReader($content, [$content->newsModel], ['en']);

    $hidden = queryContent($content, 'news', 'locale=es', $translator);

    expect($hidden->getStatusCode())->toBe(400)
        ->and(json($hidden, 'errors'))->toBe(['locale' => 'invalid'])
        ->and(queryContent($content, 'news', 'locale=es')->getStatusCode())->toBe(400)
        // A role's languages limit what it edits: the others stay readable.
        ->and(json(queryContent($content, 'news', 'locale=ca', $translator), 'data.0.title'))->toBe('Hola');
});

it('never serves drafts', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Esborrany', 'en' => 'Draft']], publish: false);
    $changed = $content->record($content->newsModel, ['title' => ['ca' => 'Publicat', 'en' => 'Published']]);
    operation($content->paths, $content->session, 'records.update', ['id' => $changed, 'version' => versionOf($content->paths, $changed), 'values' => ['title' => ['ca' => 'Canviat']]]);

    $tried = queryContent($content, 'news', '');
    $preview = queryContent($content, 'news', 'preview=true');

    expect(array_column((array) json($tried, 'data'), 'title'))->toBe(['Publicat'])
        ->and($preview->getStatusCode())->toBe(403)
        ->and(json($preview, 'reason'))->toBe('forbidden');
});
