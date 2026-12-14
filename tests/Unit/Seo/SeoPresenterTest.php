<?php

declare(strict_types=1);

use Croon\Config\Environment;
use Croon\Seo\SeoDefaults;
use Croon\Seo\SeoLocaleDefaults;
use Croon\Seo\SeoPresenter;
use Croon\Seo\SeoValue;
use Croon\Seo\WebAddress;

const PAGE_IMAGE = '019a8b7c-0000-7000-8000-00000000000a';
const DEFAULT_IMAGE = '019a8b7c-0000-7000-8000-00000000000b';
const FAVICON = '019a8b7c-0000-7000-8000-00000000000c';

function seoDefaults(?bool $noIndex = null): SeoDefaults
{
    return new SeoDefaults(
        locales: [
            'ca' => new SeoLocaleDefaults('Northwind', ' · Northwind', 'Northwind, cafè', 'El cafè del barri', DEFAULT_IMAGE),
            'en' => new SeoLocaleDefaults(titleSuffix: ' | Northwind', description: 'The neighbourhood café'),
        ],
        favicon: FAVICON,
        siteUrl: 'https://example.com',
        noIndex: $noIndex,
        twitter: '@northwind',
        facebookAppId: '1234',
        profiles: ['https://instagram.com/northwind'],
    );
}

/**
 * An asset as the Content API presents it, for any ID.
 *
 * @return array<string, mixed>
 */
function presentedImage(string $id): array
{
    return ['id' => $id, 'url' => "https://example.com/media/{$id}/r1/photo.jpg", 'width' => 1200, 'height' => 630, 'alt' => "Alt {$id}"];
}

/**
 * The `meta` of a page in `$locale` of a record readable in `$locales`.
 *
 * @param  list<string>  $locales
 * @return array<string, mixed>
 */
function pageMeta(SeoValue $value, ?string $recordTitle, string $locale = 'ca', array $locales = ['ca', 'en'], bool $noIndex = false, ?SeoDefaults $defaults = null): array
{
    $presenter = new SeoPresenter($defaults ?? seoDefaults(), $noIndex, $locale, 'ca');
    $page = $presenter->page($value, $recordTitle, presentedImage(...), $locales);

    $meta = $page['meta'];

    return is_array($meta) ? array_combine(array_map(strval(...), array_keys($meta)), $meta) : [];
}

it('takes the title from the field, then the record, with the suffix', function (): void {
    expect(pageMeta(new SeoValue(title: 'Hola'), 'Notícia')['title'])->toBe('Hola · Northwind')
        ->and(pageMeta(new SeoValue(), 'Notícia')['title'])->toBe('Notícia · Northwind')
        ->and(pageMeta(new SeoValue(title: 'Hola · Northwind'), null)['title'])->toBe('Hola · Northwind')
        ->and(pageMeta(new SeoValue(), 'News', 'en')['title'])->toBe('News | Northwind');
});

it('falls back to the default title, then the site name, without the suffix', function (): void {
    $nameOnly = new SeoDefaults(['ca' => new SeoLocaleDefaults('Northwind', ' · Northwind')]);

    expect(pageMeta(new SeoValue(), null)['title'])->toBe('Northwind, cafè')
        ->and(pageMeta(new SeoValue(), null, defaults: $nameOnly)['title'])->toBe('Northwind')
        ->and(pageMeta(new SeoValue(), null, defaults: new SeoDefaults())['title'])->toBeNull();
});

it('takes the description and image from the field, then from the defaults of the language or the primary one', function (): void {
    $own = pageMeta(new SeoValue(description: 'Una notícia', image: PAGE_IMAGE), null);
    $fallback = pageMeta(new SeoValue(), null, 'en');

    expect($own['description'])->toBe('Una notícia')
        ->and($own['image'])->toBe(presentedImage(PAGE_IMAGE))
        ->and($own['twitterCard'])->toBe('summary_large_image')
        ->and($fallback['description'])->toBe('The neighbourhood café')
        // English has no image of its own: Catalan's, the primary language.
        ->and($fallback['image'])->toBe(presentedImage(DEFAULT_IMAGE))
        ->and(pageMeta(new SeoValue(), null, defaults: new SeoDefaults())['twitterCard'])->toBe('summary')
        ->and(pageMeta(new SeoValue(twitterCard: 'summary'), null)['twitterCard'])->toBe('summary');
});

it('keeps pages out of search results when the site or the field says so', function (): void {
    expect(pageMeta(new SeoValue(), null)['noIndex'])->toBeFalse()
        ->and(pageMeta(new SeoValue(noIndex: true), null)['noIndex'])->toBeTrue()
        ->and(pageMeta(new SeoValue(), null, noIndex: true)['noIndex'])->toBeTrue()
        ->and(pageMeta(new SeoValue(noIndex: true), null)['tags'])->toContain(['name' => 'robots', 'content' => 'noindex']);
});

it('hides the site outside production whatever is stored, and follows the setting in production', function (): void {
    expect(seoDefaults()->noIndexIn(Environment::Development))->toBeTrue()
        ->and(seoDefaults()->noIndexIn(Environment::Staging))->toBeTrue()
        ->and(seoDefaults(noIndex: false)->noIndexIn(Environment::Staging))->toBeTrue()
        ->and(seoDefaults()->noIndexIn(Environment::Production))->toBeFalse()
        ->and(seoDefaults(noIndex: false)->noIndexIn(Environment::Production))->toBeFalse()
        ->and(seoDefaults(noIndex: true)->noIndexIn(Environment::Production))->toBeTrue();
});

it('serves only the canonical address the field holds, since routes belong to the site', function (): void {
    $meta = pageMeta(new SeoValue(), null, 'en');
    $manual = pageMeta(new SeoValue(canonical: 'https://example.org/original'), null);

    expect($meta['canonical'])->toBeNull()
        ->and($meta)->not->toHaveKey('alternates')
        ->and($meta['links'])->toBe([])
        ->and($manual['canonical'])->toBe('https://example.org/original')
        ->and($manual['links'])->toBe([['rel' => 'canonical', 'href' => 'https://example.org/original']])
        ->and($manual)->not->toHaveKey('alternates');
});

it('lists the tags a page renders', function (): void {
    $meta = pageMeta(new SeoValue(title: 'Hola', description: 'Una notícia'), null, locales: ['ca', 'en', 'pt-BR']);

    expect($meta['tags'])->toBe([
        ['name' => 'description', 'content' => 'Una notícia'],
        ['property' => 'og:type', 'content' => 'website'],
        ['property' => 'og:title', 'content' => 'Hola'],
        ['property' => 'og:description', 'content' => 'Una notícia'],
        ['property' => 'og:site_name', 'content' => 'Northwind'],
        ['property' => 'og:locale', 'content' => 'ca'],
        ['property' => 'og:locale:alternate', 'content' => 'en'],
        ['property' => 'og:locale:alternate', 'content' => 'pt_BR'],
        ['property' => 'og:image', 'content' => 'https://example.com/media/' . DEFAULT_IMAGE . '/r1/photo.jpg'],
        ['property' => 'og:image:width', 'content' => '1200'],
        ['property' => 'og:image:height', 'content' => '630'],
        ['property' => 'og:image:alt', 'content' => 'Alt ' . DEFAULT_IMAGE],
        ['name' => 'twitter:card', 'content' => 'summary_large_image'],
        ['name' => 'twitter:site', 'content' => '@northwind'],
        ['property' => 'fb:app_id', 'content' => '1234'],
    ]);
});

it('adds the og:url tag only with a canonical address', function (): void {
    $urls = static fn(array $meta): array => array_values(array_filter(
        (array) $meta['tags'],
        static fn(mixed $tag): bool => is_array($tag) && ($tag['property'] ?? null) === 'og:url',
    ));

    expect($urls(pageMeta(new SeoValue(), null)))->toBe([])
        ->and($urls(pageMeta(new SeoValue(canonical: 'https://example.org/original'), null)))->toBe([['property' => 'og:url', 'content' => 'https://example.org/original']]);
});

it('serves the value with its image as an asset', function (): void {
    $presenter = new SeoPresenter(seoDefaults(), false, 'ca', 'ca');
    $page = $presenter->page(new SeoValue('Hola', image: PAGE_IMAGE), null, static fn(string $id): mixed => null, ['ca']);

    expect(array_diff_key($page, ['meta' => true]))->toBe(['title' => 'Hola', 'description' => null, 'image' => null, 'noIndex' => false, 'canonical' => null, 'twitterCard' => null])
        ->and(is_array($page['meta']) ? $page['meta']['canonical'] : 'none')->toBeNull();
});

it('describes the site in a language, falling back to the primary one', function (): void {
    $site = (new SeoPresenter(seoDefaults(), true, 'en', 'ca'))->site(presentedImage(...));

    expect($site)->toBe([
        'locale' => 'en',
        'siteName' => 'Northwind',
        'titleSuffix' => ' | Northwind',
        'title' => 'Northwind, cafè',
        'description' => 'The neighbourhood café',
        'image' => presentedImage(DEFAULT_IMAGE),
        'favicon' => presentedImage(FAVICON),
        'appleTouchIcon' => null,
        'icons' => [],
        'siteUrl' => 'https://example.com',
        'noIndex' => true,
        'twitter' => '@northwind',
        'facebookAppId' => '1234',
        'profiles' => ['https://instagram.com/northwind'],
    ]);
});

/**
 * An icon as the Content API presents it.
 *
 * @return array<string, mixed>
 */
function presentedIcon(string $mime, int $size = 512): array
{
    return ['id' => 'icon', 'mime' => $mime, 'url' => 'https://example.com/media/icon/' . ($mime === 'image/png' ? 'icon.png' : 'icon.svg'), 'width' => $size, 'height' => $size];
}

it('describes the icon links: an SVG favicon with its own iPhone icon, or a PNG one that serves as both', function (): void {
    $icons = static fn(SeoDefaults $defaults, array $assets): mixed => (new SeoPresenter($defaults, false, 'ca', 'ca'))
        ->site(static fn(string $id): mixed => $assets[$id] ?? null)['icons'];
    $svg = ['svg' => ['id' => 'svg', 'mime' => 'image/svg+xml', 'url' => 'https://example.com/media/svg/icon.svg', 'width' => 24, 'height' => 24], 'touch' => presentedIcon('image/png', 180), 'png' => presentedIcon('image/png', 512), 'small' => presentedIcon('image/png', 64)];

    expect($icons(new SeoDefaults(favicon: 'svg', appleTouchIcon: 'touch'), $svg))->toBe([
        ['rel' => 'icon', 'type' => 'image/svg+xml', 'href' => 'https://example.com/media/svg/icon.svg'],
        ['rel' => 'apple-touch-icon', 'type' => 'image/png', 'sizes' => '180x180', 'href' => 'https://example.com/media/icon/icon.png'],
    ])
        // An SVG favicon alone has no iPhone icon to derive.
        ->and($icons(new SeoDefaults(favicon: 'svg'), $svg))->toHaveCount(1)
        ->and($icons(new SeoDefaults(favicon: 'png'), $svg))->toBe([
            ['rel' => 'icon', 'type' => 'image/png', 'sizes' => '512x512', 'href' => 'https://example.com/media/icon/icon.png'],
            ['rel' => 'apple-touch-icon', 'type' => 'image/png', 'sizes' => '512x512', 'href' => 'https://example.com/media/icon/icon.png'],
        ])
        // A PNG favicon smaller than 180 pixels is not offered as an iPhone icon.
        ->and($icons(new SeoDefaults(favicon: 'small'), $svg))->toHaveCount(1)
        ->and($icons(new SeoDefaults(favicon: 'wide'), $svg + ['wide' => ['id' => 'wide', 'mime' => 'image/png', 'url' => 'https://example.com/w.png', 'width' => 400, 'height' => 200]]))->toHaveCount(1)
        ->and($icons(new SeoDefaults(appleTouchIcon: 'touch'), $svg))->toHaveCount(1)
        ->and($icons(new SeoDefaults(favicon: 'gone'), $svg))->toBe([])
        ->and($icons(new SeoDefaults(), $svg))->toBe([]);
});

it('finds where the defaults use an asset', function (): void {
    expect(seoDefaults()->placesOf(FAVICON))->toBe(['favicon'])
        ->and(seoDefaults()->placesOf(DEFAULT_IMAGE))->toBe(['locales.ca.image'])
        ->and(seoDefaults()->placesOf(PAGE_IMAGE))->toBe([]);
});

it('finds the iPhone icon among the places of an asset', function (): void {
    expect((new SeoDefaults(appleTouchIcon: FAVICON))->placesOf(FAVICON))->toBe(['appleTouchIcon'])
        ->and((new SeoDefaults(favicon: FAVICON, appleTouchIcon: FAVICON))->placesOf(FAVICON))->toBe(['favicon', 'appleTouchIcon']);
});

it('reads stored defaults leniently', function (): void {
    $defaults = SeoDefaults::fromStored([
        'locales' => ['ca' => ['siteName' => 'Northwind', 'title' => 12]],
        'siteUrl' => 'not a url',
        'noIndex' => 'yes',
        'twitter' => 'northwind',
        'profiles' => ['https://example.com/a', 3],
        'urlPatterns' => ['m_news00000001' => '/news/{slug}'],
        'homeRecord' => '019a8b7c-0000-7000-8000-00000000000a',
    ]);

    expect($defaults->toArray())->toBe([
        'locales' => ['ca' => ['siteName' => 'Northwind']],
        'favicon' => null,
        'appleTouchIcon' => null,
        'siteUrl' => null,
        'noIndex' => null,
        'twitter' => null,
        'facebookAppId' => null,
        'profiles' => ['https://example.com/a'],
    ])->and(SeoDefaults::fromStored('broken')->toArray()['locales'])->toBe([]);
});

it('accepts only the characters a URI allows in addresses', function (string $address, bool $valid): void {
    expect(WebAddress::isValid($address))->toBe($valid);
})->with([
    'a plain address' => ['https://example.com/a/b?c=d&e=f#g', true],
    'percent-encoded text' => ['https://example.com/ol%C3%A1%20mundo', true],
    'markup after a quote' => ['https://a.com/"><script>', false],
    'a quote' => ['https://a.com/x"y', false],
    'angle brackets' => ['https://a.com/<b>', false],
    'a backtick' => ['https://a.com/`x`', false],
    'braces' => ['https://a.com/{x}', false],
    'a pipe' => ['https://a.com/a|b', false],
    'a caret' => ['https://a.com/a^b', false],
    'a backslash' => ['https://a.com/a\\b', false],
    'a space' => ['https://a.com/a b', false],
    'a line break' => ["https://a.com/a\nb", false],
    'a control character' => ["https://a.com/a\x07", false],
    'text that is not ASCII' => ['https://a.com/olá', false],
]);
