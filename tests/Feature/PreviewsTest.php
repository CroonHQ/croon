<?php

declare(strict_types=1);

use Croon\Auth\ActorType;
use Croon\Previews\PreviewCredentials;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\FrozenClock;
use Symfony\Component\HttpFoundation\Response;

/**
 * A content fixture whose `news` model has a translated slug field, with
 * previews set up at `https://site.example/api/preview`.
 */
function previewContent(): ContentFixture
{
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'localized' => true, 'settings' => ['source' => $content->fields['title']]]);
    operation($content->paths, $content->session, 'previews.settings.update', ['entryUrl' => 'https://site.example/api/preview']);

    return $content;
}

/**
 * Signs in a person with a custom role that manages the content of these
 * models only, and returns their session.
 *
 * @param  list<string>  $models
 */
function scopedEditor(ContentFixture $content, array $models): string
{
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', [
        'name' => 'Narrow editors',
        'permissions' => ['content.manage'],
        'scope' => ['models' => array_map(static fn(string $id): array => ['modelId' => $id, 'actions' => ['read', 'edit']], $models), 'locales' => null],
    ]), 'role.id');
    createUser($content->paths, $role, 'narrow@example.com');

    return signIn($content->paths, 'narrow@example.com');
}

/**
 * The query parameters of the link `previews.link` answers.
 *
 * @param  array<string, mixed>  $input
 * @return array<mixed>
 */
function previewLink(ContentFixture $content, string $session, array $input): array
{
    $response = operation($content->paths, $session, 'previews.link', $input);
    expect($response->getStatusCode())->toBe(200);
    parse_str((string) parse_url(jsonText($response, 'url'), PHP_URL_QUERY), $query);

    return $query;
}

/**
 * The preview credential of a link's query parameters.
 *
 * @param  array<mixed>  $query
 */
function previewToken(array $query): string
{
    return is_string($query['token'] ?? null) ? $query['token'] : '';
}

it('lets admins set where the site starts previews, and everyone who edits read it', function (): void {
    $content = ContentFixture::create();
    $editor = scopedEditor($content, [$content->newsModel]);

    expect(json(operation($content->paths, $editor, 'previews.settings.get'), 'entryUrl'))->toBeNull()
        ->and(json(operation($content->paths, $content->session, 'previews.settings.update', ['entryUrl' => 'ftp://site.example']), 'errors.entryUrl'))->toBe('invalid')
        ->and(json(operation($content->paths, $content->session, 'previews.settings.update', ['entryUrl' => 'https://site.example/preview#x']), 'errors.entryUrl'))->toBe('invalid')
        ->and(operation($content->paths, $editor, 'previews.settings.update', ['entryUrl' => 'https://site.example/api/preview'])->getStatusCode())->toBe(403)
        ->and(json(operation($content->paths, $content->session, 'previews.settings.update', ['entryUrl' => 'https://site.example/api/preview?site=docs']), 'entryUrl'))->toBe('https://site.example/api/preview?site=docs')
        ->and(json(operation($content->paths, $editor, 'previews.settings.get'), 'entryUrl'))->toBe('https://site.example/api/preview?site=docs')
        ->and(json(operation($content->paths, $content->session, 'previews.settings.update', ['entryUrl' => '']), 'entryUrl'))->toBeNull();
});

it('links a record to the site with its model, language, and slug, never its address', function (): void {
    $content = previewContent();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'slug' => ['ca' => 'hola', 'en' => 'hello']], publish: false);
    $response = operation($content->paths, $content->session, 'previews.link', ['id' => $news, 'locale' => 'en']);
    $query = previewLink($content, $content->session, ['id' => $news, 'locale' => 'en']);

    expect(jsonText($response, 'url'))->toStartWith('https://site.example/api/preview?model=news&id=')
        ->and(jsonText($response, 'expiresAt'))->not->toBe('')
        ->and($query)->toMatchArray(['model' => 'news', 'id' => $news, 'locale' => 'en', 'slug' => 'hello'])
        ->and(previewToken($query))->toStartWith('crp_')
        ->and(previewLink($content, $content->session, ['id' => $news])['locale'])->toBe('ca');
});

it('links singletons without a slug, and refuses models without pages or before previews are set up', function (): void {
    $content = ContentFixture::create();
    $home = $content->record($content->pageModel, ['heading' => ['ca' => 'Inici']]);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);

    expect(json(operation($content->paths, $content->session, 'previews.link', ['id' => $home]), 'reason'))->toBe('previews_off');

    operation($content->paths, $content->session, 'previews.settings.update', ['entryUrl' => 'https://site.example/api/preview']);

    expect(previewLink($content, $content->session, ['id' => $home]))->toMatchArray(['model' => 'home', 'id' => $home])
        ->and(previewLink($content, $content->session, ['id' => $home]))->not->toHaveKey('slug')
        ->and(operation($content->paths, $content->session, 'previews.link', ['id' => $news])->getStatusCode())->toBe(409)
        ->and(json(operation($content->paths, $content->session, 'previews.link', ['id' => $news]), 'reason'))->toBe('no_page')
        ->and(json(operation($content->paths, $content->session, 'previews.link', ['id' => $home, 'locale' => 'fr']), 'errors.locale'))->toBe('invalid');
});

it('answers records of models the person cannot read as missing', function (): void {
    $content = previewContent();
    $home = $content->record($content->pageModel, ['heading' => ['ca' => 'Inici']]);
    $editor = scopedEditor($content, [$content->newsModel]);

    expect(operation($content->paths, $editor, 'previews.link', ['id' => $home])->getStatusCode())->toBe(404);
});

it('serves a person drafts of the models their role reads, and published versions of the rest', function (): void {
    $content = previewContent();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    operation($content->paths, $content->session, 'records.update', ['id' => $tech, 'version' => versionOf($content->paths, $tech), 'values' => ['name' => 'Tech (draft)']]);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Publicat', 'en' => 'Published'], 'slug' => ['ca' => 'publicat'], 'category' => $tech]);
    operation($content->paths, $content->session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['title' => ['ca' => 'Esborrany']]]);
    $editor = scopedEditor($content, [$content->newsModel]);
    $token = previewToken(previewLink($content, $editor, ['id' => $news]));

    $preview = $content->get("/api/content/news/{$news}?preview=true&include=category", $token);
    $published = $content->get("/api/content/news/{$news}?include=category", $token);
    $categories = $content->get('/api/content/category?preview=true', $token);

    expect($preview->getStatusCode())->toBe(200)
        ->and(json($preview, 'data.title'))->toBe('Esborrany')
        ->and(json($preview, 'data.category.name'))->toBe('Tech')
        ->and(json($categories, 'data.0.name'))->toBe('Tech')
        ->and(json($published, 'data.title'))->toBe('Publicat')
        ->and($preview->headers->get('Cache-Control'))->toBe('no-store, private');
});

it('serves an admin drafts of every model, and hidden languages', function (): void {
    $content = previewContent();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech'], publish: false);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'slug' => ['ca' => 'hola']], publish: false);
    $token = previewToken(previewLink($content, $content->session, ['id' => $news]));

    expect(json($content->get('/api/content/category?preview=true', $token), 'data.0.id'))->toBe($tech)
        ->and(json($content->get('/api/content?preview=true', $token), 'locales.2.code'))->toBe('es');
});

it('refuses altered, expired, and orphaned credentials', function (): void {
    $content = previewContent();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'slug' => ['ca' => 'hola']]);
    $editor = scopedEditor($content, [$content->newsModel]);
    $token = previewToken(previewLink($content, $editor, ['id' => $news]));
    [$payload, $signature] = explode('.', $token);
    $narrow = testContainer($content->paths)->users()->findByEmail('narrow@example.com') ?? throw new LogicException('No narrow editor.');

    $clock = new FrozenClock();
    $credentials = new PreviewCredentials(testContainer($content->paths)->config()->secret, $clock, testContainer($content->paths)->authenticator());
    $actor = testContainer($content->paths)->authenticator()->actor(ActorType::User, $narrow->id);
    $issued = $actor === null ? '' : $credentials->issue($actor)['credential'];

    expect($content->get('/api/content/news', $payload . '.' . strrev($signature))->getStatusCode())->toBe(401)
        ->and($content->get('/api/content/news', 'crp_' . base64_encode('{"type":"user"}') . '.' . $signature)->getStatusCode())->toBe(401)
        ->and($credentials->resolve($issued)?->id)->toBe($narrow->id);

    $clock->advance('PT1H');

    expect($credentials->resolve($issued))->toBeNull();

    operation($content->paths, $content->session, 'users.deactivate', ['id' => $narrow->id]);

    expect($content->get('/api/content/news', $token)->getStatusCode())->toBe(401);
});

it('applies the person’s current role at each request', function (): void {
    $content = previewContent();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Publicat', 'en' => 'Published'], 'slug' => ['ca' => 'publicat']]);
    operation($content->paths, $content->session, 'records.update', ['id' => $news, 'version' => versionOf($content->paths, $news), 'values' => ['title' => ['ca' => 'Esborrany']]]);
    $editor = scopedEditor($content, [$content->newsModel]);
    $token = previewToken(previewLink($content, $editor, ['id' => $news]));
    $narrow = testContainer($content->paths)->users()->findByEmail('narrow@example.com') ?? throw new LogicException('No narrow editor.');
    $title = static fn(Response $response): mixed => json($response, 'data.title');

    expect($title($content->get("/api/content/news/{$news}?preview=true", $token)))->toBe('Esborrany');

    $readers = jsonText(operation($content->paths, $content->session, 'roles.create', [
        'name' => 'Category readers',
        'permissions' => ['content.manage'],
        'scope' => ['models' => [['modelId' => $content->categoryModel, 'actions' => ['read']]], 'locales' => null],
    ]), 'role.id');
    operation($content->paths, $content->session, 'users.updateRole', ['id' => $narrow->id, 'role' => $readers]);

    expect($title($content->get("/api/content/news/{$news}?preview=true", $token)))->toBe('Publicat');
});

it('stops a credential opened by an API token once the token is revoked', function (): void {
    $content = previewContent();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'slug' => ['ca' => 'hola']]);
    $created = operation($content->paths, $content->session, 'tokens.create', ['name' => 'Agent', 'role' => 'editor', 'readOnly' => true]);
    $token = previewToken(previewLink($content, jsonText($created, 'secret'), ['id' => $news]));

    expect($content->get('/api/content/news?preview=true', $token)->getStatusCode())->toBe(200);

    operation($content->paths, $content->session, 'tokens.revoke', ['id' => jsonText($created, 'token.id')]);

    expect($content->get('/api/content/news?preview=true', $token)->getStatusCode())->toBe(401);
});

it('stops the preview links of a suspended person until a team lets them in', function (): void {
    $content = previewContent();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'slug' => ['ca' => 'hola']], publish: false);
    $token = previewToken(previewLink($content, scopedEditor($content, [$content->newsModel]), ['id' => $news]));

    expect($content->get('/api/content/news', $token)->getStatusCode())->toBe(200);

    testTeam(false);

    expect($content->get('/api/content/news', $token)->getStatusCode())->toBe(401);

    testTeam(true);

    expect($content->get('/api/content/news', $token)->getStatusCode())->toBe(200);
});
