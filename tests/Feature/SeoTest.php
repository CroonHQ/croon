<?php

declare(strict_types=1);

use Croon\Config\Environment;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * The fixture's content with a slug and a translated `seo` field on news,
 * and two images and a JPEG favicon candidate in the library.
 *
 * @return array{0: ContentFixture, 1: array{photo: string, png: string, pdf: string}}
 */
function seoContent(): array
{
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'localized' => true]);
    $content->addField($content->newsModel, ['apiKey' => 'seo', 'type' => 'seo', 'label' => 'SEO', 'localized' => true]);
    $assets = [
        'photo' => MediaFiles::asset($content->paths, $content->session, 'share.jpg', MediaFiles::jpeg(1200, 630)),
        'png' => MediaFiles::asset($content->paths, $content->session, 'icon.png', MediaFiles::png(64, 64)),
        'pdf' => MediaFiles::asset($content->paths, $content->session, 'guide.pdf', "%PDF-1.4\n%%EOF\n"),
    ];

    return [$content, $assets];
}

/**
 * Changes the SEO defaults as the fixture's admin and fails unless it works.
 *
 * @param  array<string, mixed>  $input
 */
function updateSeoDefaults(ContentFixture $content, array $input): void
{
    $response = operation($content->paths, $content->session, 'seo.defaults.update', $input);

    if ($response->getStatusCode() !== 200) {
        throw new LogicException('seo.defaults.update failed: ' . $response->getContent());
    }
}

it('starts without defaults, kept out of search results outside production', function (): void {
    [$content] = seoContent();
    $response = operation($content->paths, $content->session, 'seo.defaults.get');

    expect(body($response))->toBe([
        'defaults' => [
            'locales' => [],
            'favicon' => null,
            'appleTouchIcon' => null,
            'siteUrl' => null,
            'noIndex' => null,
            'twitter' => null,
            'facebookAppId' => null,
            'profiles' => [],
        ],
        'noIndex' => true,
        'environment' => 'development',
    ])->and((string) $response->getContent())->toContain('"locales":{}');
});

it('lets only admins change the defaults, which everyone signed in reads', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    createUser($paths, Role::Developer, 'dev@example.com');
    createUser($paths, Role::Editor, 'editor@example.com');
    $admin = signIn($paths);
    $developer = signIn($paths, 'dev@example.com');
    $editor = signIn($paths, 'editor@example.com');
    $input = ['locales' => ['en' => ['siteName' => 'Northwind']]];

    expect(operation($paths, $developer, 'seo.defaults.update', $input)->getStatusCode())->toBe(403)
        ->and(operation($paths, $editor, 'seo.defaults.update', $input)->getStatusCode())->toBe(403)
        ->and(json(operation($paths, $admin, 'seo.defaults.update', $input), 'defaults.locales'))->toBe(['en' => ['siteName' => 'Northwind']])
        ->and(json(operation($paths, $editor, 'seo.defaults.get'), 'defaults.locales.en.siteName'))->toBe('Northwind');
});

it('changes the defaults of the languages sent and keeps the rest', function (): void {
    [$content, $assets] = seoContent();
    updateSeoDefaults($content, [
        'locales' => [
            'en' => ['siteName' => ' Northwind ', 'titleSuffix' => ' | Northwind', 'description' => "The neighbourhood\ncafé"],
            'ca' => ['siteName' => 'Northwind', 'title' => 'Northwind, cafè', 'image' => $assets['photo']],
        ],
        'siteUrl' => 'https://example.com/',
        'twitter' => 'northwind',
        'profiles' => ['https://instagram.com/northwind'],
    ]);
    updateSeoDefaults($content, ['locales' => ['en' => null, 'es' => ['description' => 'El café del barrio']], 'noIndex' => false]);
    $defaults = json(operation($content->paths, $content->session, 'seo.defaults.get'), 'defaults');

    expect($defaults)->toBe([
        'locales' => [
            'ca' => ['siteName' => 'Northwind', 'title' => 'Northwind, cafè', 'image' => $assets['photo']],
            'es' => ['description' => 'El café del barrio'],
        ],
        'favicon' => null,
        'appleTouchIcon' => null,
        'siteUrl' => 'https://example.com',
        'noIndex' => false,
        'twitter' => '@northwind',
        'facebookAppId' => null,
        'profiles' => ['https://instagram.com/northwind'],
    ]);
});

it('validates the defaults', function (): void {
    [$content, $assets] = seoContent();
    $invalid = [
        'locales' => [
            'fr' => ['siteName' => 'Northwind'],
            'ca' => ['siteName' => str_repeat('a', 101), 'titleSuffix' => str_repeat('a', 61), 'image' => $assets['pdf'], 'keywords' => 'a'],
            'en' => ['image' => '019a8b7c-0000-7000-8000-000000000000'],
        ],
        'favicon' => $assets['photo'],
        'siteUrl' => 'https://example.com/?page=1',
        'noIndex' => 'yes',
        'twitter' => '@not a handle',
        'facebookAppId' => 'abc',
        'profiles' => ['https://example.com/a', 'https://example.com/a', 'ftp://example.com'],
    ];
    $unknown = operation($content->paths, $content->session, 'seo.defaults.update', $invalid + ['environment' => 'production']);
    $response = operation($content->paths, $content->session, 'seo.defaults.update', $invalid);

    expect($unknown->getStatusCode())->toBe(422)
        ->and(json($unknown, 'errors'))->toBe(['environment' => 'unknown'])
        ->and($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe([
            'twitter' => 'invalid',
            'facebookAppId' => 'invalid',
            'noIndex' => 'invalid',
            'locales.fr' => 'unknown_locale',
            'locales.ca.keywords' => 'unknown',
            'locales.ca.image' => 'kind_not_allowed',
            'locales.ca.siteName' => 'too_long',
            'locales.ca.titleSuffix' => 'too_long',
            'locales.en.image' => 'invalid_reference',
            'favicon' => 'unsupported_type',
            'siteUrl' => 'invalid',
            'profiles.1' => 'duplicate',
            'profiles.2' => 'invalid',
        ]);
});

it('accepts a PNG or a square SVG as the favicon, and refuses anything else', function (): void {
    [$content, $assets] = seoContent();
    $svg = static fn(string $name, string $attributes): string => MediaFiles::asset($content->paths, $content->session, $name, '<svg xmlns="http://www.w3.org/2000/svg" ' . $attributes . '><circle cx="12" cy="12" r="10"/></svg>');
    $favicon = static fn(string $id): mixed => json(operation($content->paths, $content->session, 'seo.defaults.update', ['favicon' => $id]), 'errors');

    expect($favicon($assets['png']))->toBeNull()
        ->and($favicon($svg('square.svg', 'viewBox="0 0 24 24"')))->toBeNull()
        ->and($favicon($svg('sized.svg', 'width="64" height="64"')))->toBeNull()
        // The size cannot be read: an SVG scales, so it is accepted.
        ->and($favicon($svg('unsized.svg', '')))->toBeNull()
        ->and($favicon($svg('wide.svg', 'viewBox="0 0 48 24"')))->toBe(['favicon' => 'not_square'])
        ->and($favicon($svg('tall.svg', 'width="10" height="20"')))->toBe(['favicon' => 'not_square'])
        ->and($favicon($assets['photo']))->toBe(['favicon' => 'unsupported_type'])
        ->and($favicon($assets['pdf']))->toBe(['favicon' => 'kind_not_allowed']);
});

it('accepts a square PNG of at least 180 pixels as the iPhone icon, and refuses anything else', function (): void {
    [$content, $assets] = seoContent();
    $asset = static fn(string $name, string $bytes): string => MediaFiles::asset($content->paths, $content->session, $name, $bytes);
    $icon = static fn(string $id): mixed => json(operation($content->paths, $content->session, 'seo.defaults.update', ['appleTouchIcon' => $id]), 'errors');

    expect($icon($asset('touch.png', MediaFiles::png(180, 180))))->toBeNull()
        ->and($icon($asset('touch-large.png', MediaFiles::png(512, 512))))->toBeNull()
        ->and($icon($asset('small.png', MediaFiles::png(179, 179))))->toBe(['appleTouchIcon' => 'too_small'])
        ->and($icon($asset('wide.png', MediaFiles::png(300, 200))))->toBe(['appleTouchIcon' => 'not_square'])
        ->and($icon($asset('touch.jpg', MediaFiles::jpeg(200, 200))))->toBe(['appleTouchIcon' => 'unsupported_type'])
        ->and($icon($asset('touch.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>')))->toBe(['appleTouchIcon' => 'unsupported_type'])
        ->and($icon($assets['pdf']))->toBe(['appleTouchIcon' => 'kind_not_allowed']);
});

it('refuses an SVG as a sharing image, in the defaults and in SEO fields, since social networks do not show it', function (): void {
    [$content] = seoContent();
    $icon = MediaFiles::asset($content->paths, $content->session, 'icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>');
    $defaults = operation($content->paths, $content->session, 'seo.defaults.update', ['locales' => ['ca' => ['image' => $icon]]]);
    $record = operation($content->paths, $content->session, 'records.create', [
        'modelId' => $content->newsModel,
        'values' => ['title' => ['ca' => 'Hola'], 'seo' => ['ca' => ['image' => $icon]]],
    ]);

    expect(json($defaults, 'errors'))->toBe(['locales.ca.image' => 'unsupported_type'])
        ->and(json($record, 'errors'))->toBe(['seo' => 'unsupported_type']);
});

it('counts the assets of the defaults as used, so they cannot be deleted', function (): void {
    [$content, $assets] = seoContent();
    updateSeoDefaults($content, ['favicon' => $assets['png'], 'locales' => ['en' => ['image' => $assets['photo']]]]);
    $refused = operation($content->paths, $content->session, 'assets.delete', ['id' => $assets['png']]);

    expect(json(operation($content->paths, $content->session, 'assets.usage', ['id' => $assets['photo']]), 'settings'))->toBe(['seo.locales.en.image'])
        ->and($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'usage'))->toBe(['links' => [], 'total' => 0, 'settings' => ['seo.favicon']]);

    updateSeoDefaults($content, ['favicon' => null]);

    expect(operation($content->paths, $content->session, 'assets.delete', ['id' => $assets['png']])->getStatusCode())->toBe(200);
});

it('checks SEO values and counts their image where the asset is used', function (): void {
    [$content, $assets] = seoContent();
    $save = static fn(array $seo): mixed => json(operation($content->paths, $content->session, 'records.create', [
        'modelId' => $content->newsModel,
        'values' => ['title' => ['ca' => 'Hola'], 'seo' => ['ca' => $seo]],
    ]), 'errors');

    expect($save(['image' => $assets['pdf']]))->toBe(['seo' => 'kind_not_allowed'])
        ->and($save(['image' => '019a8b7c-0000-7000-8000-000000000000']))->toBe(['seo' => 'invalid_reference'])
        ->and($save(['title' => str_repeat('a', 301)]))->toBe(['seo.ca' => 'too_long'])
        ->and($save(['canonical' => '/relative']))->toBe(['seo.ca' => 'invalid'])
        ->and($save(['title' => 'Hola', 'image' => $assets['photo']]))->toBeNull()
        ->and(json(operation($content->paths, $content->session, 'assets.usage', ['id' => $assets['photo']]), 'total'))->toBe(1)
        ->and(operation($content->paths, $content->session, 'assets.delete', ['id' => $assets['photo']])->getStatusCode())->toBe(409)
        ->and(json(operation($content->paths, $content->session, 'records.list', ['modelId' => $content->newsModel]), 'records.0.draft.seo'))
        ->toBe(['ca' => ['title' => 'Hola', 'image' => $assets['photo']]])
        ->and(json($content->get('/api/content/news?filter[seo]=x', $content->contentToken()), 'errors'))->toHaveKey('filter.seo');
});

it('describes the site with its SEO defaults in the language asked for', function (): void {
    [$content, $assets] = seoContent();
    updateSeoDefaults($content, [
        'locales' => [
            'ca' => ['siteName' => 'Northwind', 'titleSuffix' => ' · Northwind', 'image' => $assets['photo']],
            'en' => ['titleSuffix' => ' | Northwind', 'description' => 'The neighbourhood café'],
            'es' => ['siteName' => 'Northwind ES'],
        ],
        'favicon' => $assets['png'],
        'siteUrl' => 'https://example.com',
        'facebookAppId' => '1234',
    ]);
    $english = $content->get('/api/content?locale=en');

    expect(json($english, 'seo'))->toMatchArray([
        'locale' => 'en',
        'siteName' => 'Northwind',
        'titleSuffix' => ' | Northwind',
        'title' => null,
        'description' => 'The neighbourhood café',
        'siteUrl' => 'https://example.com',
        'noIndex' => true,
        'twitter' => null,
        'facebookAppId' => '1234',
        'profiles' => [],
    ])
        ->and(json($english, 'seo.image.id'))->toBe($assets['photo'])
        ->and(json($english, 'seo.image.url'))->toBe("http://localhost/media/{$assets['photo']}/r1/share.jpg")
        ->and(json($english, 'seo.favicon.mime'))->toBe('image/png')
        ->and(json($english, 'seo'))->not->toHaveKey('urlPatterns')
        ->and($english->getContent())->not->toContain('"home"')
        ->and(json($content->get('/api/content'), 'seo.locale'))->toBe('ca')
        ->and($content->get('/api/content?locale=es')->getStatusCode())->toBe(400)
        ->and(json($content->get('/api/content?locale=xx'), 'errors'))->toBe(['locale' => 'invalid'])
        ->and(json($content->get('/api/content?locale=es&preview=true', $content->contentToken(preview: true)), 'seo.siteName'))->toBe('Northwind ES');

    // Outside production the site stays hidden, whatever the defaults say.
    updateSeoDefaults($content, ['noIndex' => false]);

    expect(json($content->get('/api/content'), 'seo.noIndex'))->toBeTrue()
        ->and(json(operation($content->paths, $content->session, 'seo.defaults.get'), 'noIndex'))->toBeTrue();
});

it('indexes production sites unless their defaults or a page say otherwise', function (): void {
    $paths = TemporaryInstallation::create(installed: true, environment: Environment::Production);
    createUser($paths, Role::Admin);
    $admin = signIn($paths);
    $model = json(operation($paths, $admin, 'models.create', ['apiKey' => 'page', 'kind' => 'collection', 'label' => 'Pages', 'publicRead' => true]), 'model.id');
    operation($paths, $admin, 'fields.create', ['modelId' => $model, 'apiKey' => 'seo', 'type' => 'seo', 'label' => 'SEO']);
    $create = static fn(array $seo): mixed => json(operation($paths, $admin, 'records.create', ['modelId' => $model, 'values' => ['seo' => $seo], 'publish' => true]), 'record.id');
    $open = $create(['title' => 'Open']);
    $hidden = $create(['title' => 'Hidden', 'noIndex' => true]);
    $pageNoIndex = static fn(mixed $id): mixed => json(request('GET', '/api/content/page/' . (is_string($id) ? $id : ''), $paths->root), 'data.seo.meta.noIndex');

    expect(json(request('GET', '/api/content', $paths->root), 'seo.noIndex'))->toBeFalse()
        ->and(json(operation($paths, $admin, 'seo.defaults.get'), 'noIndex'))->toBeFalse()
        ->and($pageNoIndex($open))->toBeFalse()
        ->and($pageNoIndex($hidden))->toBeTrue()
        ->and(json(operation($paths, $admin, 'seo.defaults.update', ['noIndex' => true]), 'noIndex'))->toBeTrue()
        ->and(json(request('GET', '/api/content', $paths->root), 'seo.noIndex'))->toBeTrue()
        ->and($pageNoIndex($open))->toBeTrue();
});

it('refuses addresses with characters a URI does not allow', function (): void {
    [$content] = seoContent();
    $defaults = operation($content->paths, $content->session, 'seo.defaults.update', [
        'siteUrl' => 'https://a.com/"><script>',
        'profiles' => ['https://a.com/x"y'],
    ]);
    $record = operation($content->paths, $content->session, 'records.create', [
        'modelId' => $content->newsModel,
        'values' => ['title' => ['ca' => 'Hola'], 'seo' => ['ca' => ['canonical' => 'https://a.com/"><script>']]],
    ]);

    expect(json($defaults, 'errors'))->toBe(['siteUrl' => 'invalid', 'profiles.0' => 'invalid'])
        ->and(json($record, 'errors'))->toBe(['seo.ca' => 'invalid']);
});

/**
 * Replaces an asset's file as the fixture's admin and answers the errors.
 */
function replacedWith(ContentFixture $content, string $id, string $name, string $bytes): mixed
{
    return json(operation($content->paths, $content->session, 'assets.replace', [
        'id' => $id,
        'upload' => MediaFiles::upload($content->paths, $content->session, $name, $bytes),
    ]), 'errors');
}

it('keeps the favicon a PNG or a square SVG when its file is replaced', function (): void {
    [$content, $assets] = seoContent();
    updateSeoDefaults($content, ['favicon' => $assets['png'], 'locales' => ['ca' => ['image' => $assets['photo']]]]);
    $svg = static fn(string $box): string => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="' . $box . '"><circle cx="12" cy="12" r="10"/></svg>';

    expect(replacedWith($content, $assets['png'], 'icon.svg', $svg('0 0 48 24')))->toBe(['upload' => 'not_square'])
        ->and(replacedWith($content, $assets['png'], 'icon.jpg', MediaFiles::jpeg(64, 64)))->toBe(['upload' => 'unsupported_type'])
        ->and(replacedWith($content, $assets['png'], 'icon.svg', $svg('0 0 24 24')))->toBeNull()
        ->and(replacedWith($content, $assets['png'], 'icon-2.png', MediaFiles::png(128, 128)))->toBeNull()
        // A sharing image may become any image but an SVG.
        ->and(replacedWith($content, $assets['photo'], 'share.png', MediaFiles::png(1200, 630)))->toBeNull();
});

it('refuses an SVG for a favicon that is also a sharing image', function (): void {
    [$content, $assets] = seoContent();
    updateSeoDefaults($content, ['favicon' => $assets['png'], 'locales' => ['ca' => ['image' => $assets['png']]]]);

    expect(replacedWith($content, $assets['png'], 'icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>'))->toBe(['upload' => 'unsupported_type'])
        ->and(replacedWith($content, $assets['png'], 'icon-2.png', MediaFiles::png(64, 64)))->toBeNull();
});

it('keeps the iPhone icon a square PNG of at least 180 pixels when its file is replaced', function (): void {
    [$content] = seoContent();
    $touch = MediaFiles::asset($content->paths, $content->session, 'touch.png', MediaFiles::png(200, 200));
    updateSeoDefaults($content, ['appleTouchIcon' => $touch]);

    expect(replacedWith($content, $touch, 'touch.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>'))->toBe(['upload' => 'unsupported_type'])
        ->and(replacedWith($content, $touch, 'touch-small.png', MediaFiles::png(100, 100)))->toBe(['upload' => 'too_small'])
        ->and(replacedWith($content, $touch, 'touch-wide.png', MediaFiles::png(300, 200)))->toBe(['upload' => 'not_square'])
        ->and(replacedWith($content, $touch, 'touch-2.png', MediaFiles::png(256, 256)))->toBeNull();
});

it('counts the iPhone icon as used, so it cannot be deleted', function (): void {
    [$content] = seoContent();
    $touch = MediaFiles::asset($content->paths, $content->session, 'touch.png', MediaFiles::png(200, 200));
    updateSeoDefaults($content, ['appleTouchIcon' => $touch]);
    $refused = operation($content->paths, $content->session, 'assets.delete', ['id' => $touch]);

    expect(json(operation($content->paths, $content->session, 'assets.usage', ['id' => $touch]), 'settings'))->toBe(['seo.appleTouchIcon'])
        ->and($refused->getStatusCode())->toBe(409)
        ->and(json($refused, 'usage'))->toBe(['links' => [], 'total' => 0, 'settings' => ['seo.appleTouchIcon']]);

    updateSeoDefaults($content, ['appleTouchIcon' => null]);

    expect(operation($content->paths, $content->session, 'assets.delete', ['id' => $touch])->getStatusCode())->toBe(200);
});

it('serves the icon links of the favicon and the iPhone icon to sites', function (): void {
    [$content, $assets] = seoContent();
    $touch = MediaFiles::asset($content->paths, $content->session, 'touch.png', MediaFiles::png(200, 200));
    $svg = MediaFiles::asset($content->paths, $content->session, 'icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>');
    updateSeoDefaults($content, ['favicon' => $svg, 'appleTouchIcon' => $touch]);
    $seo = json($content->get('/api/content'), 'seo');

    expect(json($content->get('/api/content'), 'seo.icons'))->toBe([
        ['rel' => 'icon', 'type' => 'image/svg+xml', 'href' => "http://localhost/media/{$svg}/r1/icon.svg"],
        ['rel' => 'apple-touch-icon', 'type' => 'image/png', 'sizes' => '200x200', 'href' => "http://localhost/media/{$touch}/r1/touch.png"],
    ])
        ->and($seo)->toHaveKey('appleTouchIcon')
        ->and(json($content->get('/api/content'), 'seo.favicon.mime'))->toBe('image/svg+xml')
        ->and(json($content->get('/api/content'), 'seo.appleTouchIcon.id'))->toBe($touch);

    // A PNG favicon of 64 pixels has no iPhone icon to derive; one of 200 does.
    updateSeoDefaults($content, ['favicon' => $assets['png'], 'appleTouchIcon' => null]);

    expect(array_column((array) json($content->get('/api/content'), 'seo.icons'), 'rel'))->toBe(['icon']);

    updateSeoDefaults($content, ['favicon' => $touch]);

    expect(array_column((array) json($content->get('/api/content'), 'seo.icons'), 'rel'))->toBe(['icon', 'apple-touch-icon']);
});

it('never lets a sharing image become an SVG when its file is replaced', function (): void {
    [$content, $assets] = seoContent();
    $icon = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>';
    $fieldImage = MediaFiles::asset($content->paths, $content->session, 'cover.png', MediaFiles::png(120, 63));
    $unused = MediaFiles::asset($content->paths, $content->session, 'other.png', MediaFiles::png(30, 30));
    updateSeoDefaults($content, ['locales' => ['ca' => ['image' => $assets['photo']]]]);
    operation($content->paths, $content->session, 'records.create', [
        'modelId' => $content->newsModel,
        'values' => ['title' => ['ca' => 'Hola'], 'seo' => ['ca' => ['image' => $fieldImage]]],
    ]);
    $replace = static fn(string $id): mixed => json(operation($content->paths, $content->session, 'assets.replace', [
        'id' => $id,
        'upload' => MediaFiles::upload($content->paths, $content->session, 'icon.svg', $icon),
    ]), 'errors');

    expect($replace($assets['photo']))->toBe(['upload' => 'unsupported_type'])
        ->and($replace($fieldImage))->toBe(['upload' => 'unsupported_type'])
        ->and($replace($unused))->toBeNull();
});

it('keeps SEO fields out of block models', function (): void {
    [$content] = seoContent();
    $block = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'hero', 'kind' => 'block', 'label' => 'Hero']), 'model.id');
    $response = operation($content->paths, $content->session, 'fields.create', ['modelId' => $block, 'apiKey' => 'seo', 'type' => 'seo', 'label' => 'SEO']);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['type' => 'unsupported']);
});

it('serves SEO fields with the meta of the record\'s page', function (): void {
    [$content, $assets] = seoContent();
    updateSeoDefaults($content, [
        'locales' => [
            'ca' => ['siteName' => 'Northwind', 'titleSuffix' => ' · Northwind', 'description' => 'El cafè del barri', 'image' => $assets['photo']],
            'en' => ['titleSuffix' => ' | Northwind'],
        ],
        'siteUrl' => 'https://example.com',
        'twitter' => '@northwind',
    ]);
    $news = $content->record($content->newsModel, [
        'title' => ['ca' => 'Hola', 'en' => 'Hello'],
        'slug' => ['ca' => 'hola', 'en' => 'hello'],
        'seo' => ['en' => ['title' => 'Hello, world', 'description' => 'Our first news', 'noIndex' => true]],
    ]);
    $token = $content->contentToken();
    $catalan = (array) json($content->get("/api/content/news/{$news}", $token), 'data.seo');
    $english = (array) json($content->get("/api/content/news/{$news}?locale=en", $token), 'data.seo');
    $meta = static fn(array $seo, string $key): mixed => is_array($seo['meta'] ?? null) ? $seo['meta'][$key] ?? null : null;

    expect(array_diff_key($catalan, ['meta' => true]))->toBe(['title' => null, 'description' => null, 'image' => null, 'noIndex' => false, 'canonical' => null, 'twitterCard' => null])
        ->and($meta($catalan, 'title'))->toBe('Hola · Northwind')
        ->and($meta($catalan, 'description'))->toBe('El cafè del barri')
        ->and(is_array($meta($catalan, 'image')) ? $meta($catalan, 'image')['id'] : null)->toBe($assets['photo'])
        // A development installation is never indexed.
        ->and($meta($catalan, 'noIndex'))->toBeTrue()
        // Routes belong to the site: no address is built, only the slugs it needs.
        ->and($meta($catalan, 'canonical'))->toBeNull()
        ->and($meta($catalan, 'links'))->toBe([])
        ->and(array_key_exists('alternates', (array) $catalan['meta']))->toBeFalse()
        ->and($meta($catalan, 'twitterCard'))->toBe('summary_large_image')
        ->and($meta($catalan, 'tags'))->toContain(['name' => 'twitter:site', 'content' => '@northwind'])
        ->and($english['title'])->toBe('Hello, world')
        ->and($meta($english, 'title'))->toBe('Hello, world | Northwind')
        ->and($meta($english, 'description'))->toBe('Our first news')
        ->and($meta($english, 'noIndex'))->toBeTrue()
        ->and($meta($english, 'canonical'))->toBeNull()
        ->and($meta($english, 'tags'))->toContain(['name' => 'robots', 'content' => 'noindex']);
});

it('serves the manual canonical address of the field, and nothing built from the site', function (): void {
    [$content] = seoContent();
    updateSeoDefaults($content, ['siteUrl' => 'https://example.com']);
    $news = $content->record($content->newsModel, [
        'title' => ['ca' => 'Hola', 'en' => 'Hello'],
        'slug' => ['ca' => 'hola', 'en' => 'hello'],
        'seo' => ['en' => ['canonical' => 'https://example.org/original']],
    ]);
    $token = $content->contentToken();
    $english = $content->get("/api/content/news/{$news}?locale=en", $token);
    $tags = (array) json($english, 'data.seo.meta.tags');

    expect(json($english, 'data.seo.meta.canonical'))->toBe('https://example.org/original')
        ->and(json($english, 'data.seo.meta.links'))->toBe([['rel' => 'canonical', 'href' => 'https://example.org/original']])
        ->and($tags)->toContain(['property' => 'og:url', 'content' => 'https://example.org/original'])
        ->and($tags)->toContain(['property' => 'og:locale:alternate', 'content' => 'ca'])
        ->and(json($content->get("/api/content/news/{$news}", $token), 'data.seo.meta.links'))->toBe([])
        ->and(array_column((array) json($content->get("/api/content/news/{$news}", $token), 'data.seo.meta.tags'), 'property'))->not->toContain('og:url');
});

it('refuses the address patterns and the home page that Croon no longer keeps', function (): void {
    [$content] = seoContent();
    $response = operation($content->paths, $content->session, 'seo.defaults.update', [
        'urlPatterns' => [$content->newsModel => '/news/{slug}'],
        'homeRecord' => null,
    ]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['urlPatterns' => 'unknown', 'homeRecord' => 'unknown']);
});

it('reads stored defaults that still hold patterns and drops them on the next save', function (): void {
    [$content] = seoContent();
    updateSeoDefaults($content, ['siteUrl' => 'https://example.com']);
    $database = new PDO('sqlite:' . $content->paths->storage('database.sqlite'));
    $stored = static function () use ($database): string {
        $statement = $database->query("SELECT value FROM croon_settings WHERE name = 'seo.defaults'");

        return (string) ($statement === false ? '' : $statement->fetchColumn());
    };
    $legacy = [
        ...(array) json_decode($stored(), true),
        'urlPatterns' => [$content->newsModel => '/news/{slug}'],
        'homeRecord' => '019a8b7c-0000-7000-8000-000000000000',
    ];
    $database->prepare("UPDATE croon_settings SET value = ? WHERE name = 'seo.defaults'")->execute([json_encode($legacy)]);
    $read = operation($content->paths, $content->session, 'seo.defaults.get');

    expect($read->getStatusCode())->toBe(200)
        ->and(json($read, 'defaults.siteUrl'))->toBe('https://example.com')
        ->and(json($read, 'defaults'))->not->toHaveKey('urlPatterns')
        ->and(json($read, 'defaults'))->not->toHaveKey('homeRecord');

    updateSeoDefaults($content, ['twitter' => 'northwind']);

    expect($stored())->not->toContain('urlPatterns')
        ->and($stored())->not->toContain('homeRecord');
});

it('serves the slug of each language the request may read in meta.slugs', function (): void {
    [$content] = seoContent();
    $news = $content->record($content->newsModel, [
        'title' => ['ca' => 'Hola', 'en' => 'Hello', 'es' => 'Hola'],
        'slug' => ['ca' => 'hola', 'en' => 'hello', 'es' => 'hola-es'],
    ]);
    $slugs = static fn(?string $token, string $query = ''): mixed => json($content->get("/api/content/news/{$news}{$query}", $token), 'data.meta.slugs');

    // Hidden languages show only in previews.
    expect($slugs($content->contentToken()))->toBe(['ca' => 'hola', 'en' => 'hello'])
        ->and($slugs($content->contentToken(), '?locale=en'))->toBe(['ca' => 'hola', 'en' => 'hello'])
        ->and($slugs($content->contentToken(preview: true), '?preview=true'))->toBe(['ca' => 'hola', 'en' => 'hello', 'es' => 'hola-es'])
        ->and(json($content->get('/api/content/news', $content->contentToken()), 'data.0.meta.slugs'))->toBe(['ca' => 'hola', 'en' => 'hello']);
});

it('lists in meta.slugs only the languages with a slug of their own', function (): void {
    [$content] = seoContent();
    $slugs = static fn(string $id): mixed => json($content->get("/api/content/news/{$id}", $content->contentToken()), 'data.meta.slugs');
    $fallback = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'slug' => ['ca' => 'hola']]);
    $catalanOnly = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'slug' => ['ca' => 'hola']], locales: ['ca']);
    $noSlug = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);

    // A site finds a record by its slug in a language, so another language's would lead nowhere.
    expect($slugs($fallback))->toBe(['ca' => 'hola'])
        ->and($slugs($catalanOnly))->toBe(['ca' => 'hola'])
        ->and($slugs($noSlug))->toBe([]);
});

it('serves no slug in a language without its own, rather than another language\'s', function (): void {
    [$content] = seoContent();
    $token = $content->contentToken();
    $fallback = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'slug' => ['ca' => 'hola']]);
    // Published while English was hidden, which sites now read in Catalan.
    $content->localeStatuses(['en' => 'hidden']);
    $catalanOnly = $content->record($content->newsModel, ['title' => ['ca' => 'Només català'], 'slug' => ['ca' => 'nomes-catala']]);
    $content->localeStatuses(['en' => 'public']);

    // Read in English, a record without an English slug keeps the primary
    // language's other values, but not its slug: asked for by that slug in
    // English, it would not be found.
    expect(json($content->get("/api/content/news/{$fallback}?locale=en", $token), 'data.slug'))->toBeNull()
        ->and(json($content->get("/api/content/news/{$fallback}", $token), 'data.slug'))->toBe('hola')
        ->and(json($content->get("/api/content/news/{$catalanOnly}?locale=en", $token), 'data.title'))->toBe('Només català')
        ->and(json($content->get("/api/content/news/{$catalanOnly}?locale=en", $token), 'data.slug'))->toBeNull()
        ->and(json($content->get('/api/content/news?locale=en&filter[slug]=nomes-catala', $token), 'data'))->toBe([]);
});

it('serves a slug shared by every language under each language', function (): void {
    [$content] = seoContent();
    $content->addField($content->categoryModel, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug']);
    $category = $content->record($content->categoryModel, ['name' => 'Tech', 'slug' => 'tech']);

    expect(json($content->get("/api/content/category/{$category}"), 'data.meta.slugs'))->toBe(['ca' => 'tech', 'en' => 'tech']);
});

it('gives no meta.slugs to a record of a model without a slug field', function (): void {
    [$content] = seoContent();
    $category = $content->record($content->categoryModel, ['name' => 'Tech']);
    $meta = json($content->get("/api/content/category/{$category}"), 'data.meta');

    expect($meta)->toBeArray()
        ->and($meta)->not->toHaveKey('slugs');
});

it('serves meta.slugs on records returned through include', function (): void {
    [$content] = seoContent();
    $content->addField($content->categoryModel, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug']);
    $category = $content->record($content->categoryModel, ['name' => 'Tech', 'slug' => 'tech']);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'slug' => ['ca' => 'hola', 'en' => 'hello'], 'category' => $category]);
    $included = $content->get("/api/content/news/{$news}?include=category", $content->contentToken());

    expect(json($included, 'data.category.meta.slugs'))->toBe(['ca' => 'tech', 'en' => 'tech'])
        ->and(json($included, 'data.meta.slugs'))->toBe(['ca' => 'hola', 'en' => 'hello']);
});
