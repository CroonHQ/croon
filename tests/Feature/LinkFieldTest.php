<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Symfony\Component\HttpFoundation\Response;

/**
 * A fixture whose `category` model has a slug field, and whose `home`
 * singleton links to paths, addresses, and categories.
 *
 * @return array{0: ContentFixture, 1: string}
 */
function linkFixture(): array
{
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug']);
    $field = $content->addField($content->pageModel, ['apiKey' => 'cta', 'type' => 'link', 'label' => 'Call to action', 'settings' => ['models' => [$content->categoryModel]]]);

    return [$content, $field];
}

/**
 * Saves and publishes the singleton with this link.
 *
 * @param  array<mixed>  $link
 */
function savedLink(ContentFixture $content, array $link): Response
{
    return operation($content->paths, $content->session, 'records.create', [
        'modelId' => $content->pageModel,
        'values' => ['heading' => ['ca' => 'Inici', 'en' => 'Home'], 'cta' => $link],
        'publish' => true,
    ]);
}

it('serves paths and addresses as they were written', function (array $link): void {
    [$content] = linkFixture();

    expect(savedLink($content, $link)->getStatusCode())->toBe(200)
        ->and(json($content->get('/api/content/home', $content->contentToken()), 'data.cta'))
        ->toBe(['type' => $link['type'], 'url' => $link['value']]);
})->with([
    'a path' => [['type' => 'path', 'value' => '/contact?from=home#form']],
    'an address' => [['type' => 'url', 'value' => 'https://example.com/docs']],
]);

it('refuses what is not a link', function (mixed $link): void {
    [$content] = linkFixture();
    $saved = operation($content->paths, $content->session, 'records.create', [
        'modelId' => $content->pageModel,
        'values' => ['heading' => ['ca' => 'Inici'], 'cta' => $link],
    ]);

    expect($saved->getStatusCode())->toBe(422)
        ->and(json($saved, 'errors.cta'))->toBe('invalid');
})->with([
    'text' => ['/contact'],
    'another site through two slashes' => [['type' => 'path', 'value' => '//evil.example']],
    'a path without its slash' => [['type' => 'path', 'value' => 'contact']],
    'a path with spaces' => [['type' => 'path', 'value' => '/a b']],
    'a script' => [['type' => 'url', 'value' => 'javascript:alert(1)']],
    'a record that is no ID' => [['type' => 'record', 'value' => 'home']],
    'an unknown kind' => [['type' => 'email', 'value' => 'a@example.com']],
    'more keys' => [['type' => 'path', 'value' => '/a', 'label' => 'A']],
]);

it('refuses a record outside the models the field allows', function (): void {
    [$content] = linkFixture();
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);

    expect(savedLink($content, ['type' => 'record', 'value' => $news])->getStatusCode())->toBe(422);
});

it('links to a record by its model and the slug it has now, never by an address', function (): void {
    [$content] = linkFixture();
    $category = $content->record($content->categoryModel, ['name' => 'Tech', 'slug' => 'tech']);
    savedLink($content, ['type' => 'record', 'value' => $category]);
    $read = static fn(string $query = ''): mixed => json($content->get('/api/content/home' . $query, $content->contentToken()), 'data.cta');

    expect($read())->toBe(['type' => 'record', 'record' => $category, 'model' => 'category', 'slug' => 'tech', 'title' => 'Tech'])
        ->and($read('?locale=en'))->toMatchArray(['model' => 'category', 'slug' => 'tech'])
        ->and($read())->not->toHaveKey('url');

    operation($content->paths, $content->session, 'records.update', ['id' => $category, 'version' => versionOf($content->paths, $category), 'values' => ['slug' => 'technology']]);
    operation($content->paths, $content->session, 'records.publish', ['id' => $category]);

    expect($read())->toMatchArray(['model' => 'category', 'slug' => 'technology']);
});

it('leaves out a link to a record the site cannot show', function (): void {
    [$content] = linkFixture();
    $category = $content->record($content->categoryModel, ['name' => 'Tech', 'slug' => 'tech']);
    savedLink($content, ['type' => 'record', 'value' => $category]);
    operation($content->paths, $content->session, 'records.unpublish', ['id' => $category]);

    expect(json($content->get('/api/content/home', $content->contentToken()), 'data.cta'))->toBeNull()
        ->and(json($content->get('/api/content/home?preview=true', $content->contentToken(preview: true)), 'data.cta.slug'))->toBe('tech');
});

it('serves a link\'s slug only in the languages that have their own', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'localized' => true]);
    $content->addField($content->pageModel, ['apiKey' => 'cta', 'type' => 'link', 'label' => 'Call to action', 'settings' => ['models' => [$content->newsModel]]]);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'slug' => ['ca' => 'hola']]);
    savedLink($content, ['type' => 'record', 'value' => $news]);
    $slug = static fn(string $locale): mixed => json($content->get("/api/content/home?locale={$locale}", $content->contentToken()), 'data.cta.slug');

    expect($slug('ca'))->toBe('hola')
        ->and($slug('en'))->toBeNull();
});

it('serves a null slug when the model of the linked record has no slug field', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->pageModel, ['apiKey' => 'cta', 'type' => 'link', 'label' => 'Call to action', 'settings' => ['models' => [$content->categoryModel]]]);
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    savedLink($content, ['type' => 'record', 'value' => $category]);

    expect(json($content->get('/api/content/home', $content->contentToken()), 'data.cta'))
        ->toBe(['type' => 'record', 'record' => $category, 'model' => 'category', 'slug' => null, 'title' => 'Tech']);
});

it('finds links with records.links, and cannot be included', function (): void {
    [$content] = linkFixture();
    $category = $content->record($content->categoryModel, ['name' => 'Tech', 'slug' => 'tech']);
    $page = json(savedLink($content, ['type' => 'record', 'value' => $category]), 'record.id');
    $links = operation($content->paths, $content->session, 'records.links', ['id' => $category]);

    expect(json($links, 'links.0.record.id'))->toBe($page)
        ->and($content->get('/api/content/home?include=cta', $content->contentToken())->getStatusCode())->toBe(400);
});

it('offers paths and addresses alone without models', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->pageModel, ['apiKey' => 'cta', 'type' => 'link', 'label' => 'Call to action']);
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);

    expect(savedLink($content, ['type' => 'record', 'value' => $category])->getStatusCode())->toBe(422);
});

it('serves a single block as an object', function (): void {
    $content = ContentFixture::create();
    $hero = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'hero', 'kind' => 'block', 'label' => 'Hero']), 'model.id');
    $heroId = is_string($hero) ? $hero : '';
    $content->addField($heroId, ['apiKey' => 'heading', 'type' => 'text', 'label' => 'Heading']);
    $field = $content->addField($content->pageModel, ['apiKey' => 'hero', 'type' => 'blocks', 'label' => 'Hero', 'settings' => ['models' => [$heroId], 'single' => true]]);
    $block = static fn(string $text): array => ['type' => $heroId, 'values' => ['heading' => $text]];
    $two = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->pageModel, 'values' => ['hero' => [$block('One'), $block('Two')]]]);

    expect(json($two, 'errors.hero'))->toBe('too_many');

    operation($content->paths, $content->session, 'records.create', ['modelId' => $content->pageModel, 'values' => ['hero' => [$block('Welcome')]], 'publish' => true]);
    $served = json($content->get('/api/content/home'), 'data.hero');

    expect($served)->toMatchArray(['type' => 'hero', 'heading' => 'Welcome'])
        ->and(json(operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->pageModel, 'id' => $field, 'settings' => ['models' => [$heroId]]]), 'errors'))->not->toBeNull();
});

it('refuses a single block that allows more than one', function (): void {
    $content = ContentFixture::create();
    $hero = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'hero', 'kind' => 'block', 'label' => 'Hero']), 'model.id');
    $created = operation($content->paths, $content->session, 'fields.create', ['modelId' => $content->pageModel, 'apiKey' => 'hero', 'type' => 'blocks', 'label' => 'Hero', 'settings' => ['models' => [$hero], 'single' => true, 'max' => 3]]);

    expect($created->getStatusCode())->toBe(422);
});

it('resolves links inside blocks and in the language asked for', function (): void {
    [$content] = linkFixture();
    $hero = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'hero', 'kind' => 'block', 'label' => 'Hero']), 'model.id');
    $heroId = is_string($hero) ? $hero : '';
    $content->addField($heroId, ['apiKey' => 'button', 'type' => 'link', 'label' => 'Button', 'settings' => ['models' => [$content->categoryModel]]]);
    $content->addField($content->pageModel, ['apiKey' => 'hero', 'type' => 'blocks', 'label' => 'Hero', 'settings' => ['models' => [$heroId], 'single' => true]]);
    $category = $content->record($content->categoryModel, ['name' => 'Tech', 'slug' => 'tech']);
    operation($content->paths, $content->session, 'records.create', [
        'modelId' => $content->pageModel,
        'values' => ['hero' => [['type' => $heroId, 'values' => ['button' => ['type' => 'record', 'value' => $category]]]]],
        'publish' => true,
    ]);

    expect(json($content->get('/api/content/home?locale=en', $content->contentToken()), 'data.hero.button'))
        ->toMatchArray(['type' => 'record', 'record' => $category, 'model' => 'category', 'slug' => 'tech']);
});
