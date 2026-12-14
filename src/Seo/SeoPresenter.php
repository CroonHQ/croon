<?php

declare(strict_types=1);

namespace Croon\Seo;

use Croon\Media\SvgSanitizer;

/**
 * What sites read of SEO in one language: the project's defaults for the
 * site (`GET /api/content`), and the value of an SEO field with the `meta`
 * a page renders as tags, computed from the value, the record, and the
 * defaults. Precedence, for each part of `meta`:
 *
 * - title: the field's title, else the model's fallback title field,
 *   else the record's title, each followed by the language's title
 *   suffix; else the default title, else the site's name, without the
 *   suffix;
 * - description and image: the field's, else the model's fallback
 *   fields', else the defaults';
 * - noIndex: true when the site is not indexed (set, or outside
 *   production) or the field says so;
 * - canonical: the field's; the page's own address is the site's to build,
 *   since routes belong to it;
 * - twitterCard: the field's, else `summary_large_image` with an image
 *   and `summary` without.
 *
 * Defaults left empty in a language fall back to the primary language's.
 * Every value is plain text: `tags` and `links` hold contents and
 * addresses, never markup, and a site escapes them as attribute values
 * when it renders them (as `useHead()` and Astro's attributes do).
 */
final readonly class SeoPresenter
{
    private SeoLocaleDefaults $own;

    public function __construct(
        private SeoDefaults $defaults,
        private bool $noIndex,
        private string $locale,
        string $primaryLocale,
    ) {
        $this->own = $defaults->forLocale($locale, $primaryLocale);
    }

    /**
     * The assets the defaults show in this language: the sharing image and
     * the favicon and the iPhone icon.
     *
     * @return list<string>
     */
    public function assetIds(): array
    {
        return array_values(array_filter([$this->own->image, $this->defaults->favicon, $this->defaults->appleTouchIcon], is_string(...)));
    }

    /**
     * The defaults sites read, with assets as `$asset` presents them
     * (null for one deleted since). `icons` lists the `<link>` tags of the
     * favicon and the iPhone icon (see `icons()`).
     *
     * @param  callable(string): mixed  $asset
     * @return array<string, mixed>
     */
    public function site(callable $asset): array
    {
        return [
            'locale' => $this->locale,
            'siteName' => $this->own->siteName,
            'titleSuffix' => $this->own->titleSuffix,
            'title' => $this->own->title,
            'description' => $this->own->description,
            'image' => $this->own->image === null ? null : $asset($this->own->image),
            'favicon' => $this->defaults->favicon === null ? null : $asset($this->defaults->favicon),
            'appleTouchIcon' => $this->defaults->appleTouchIcon === null ? null : $asset($this->defaults->appleTouchIcon),
            'icons' => $this->icons($asset),
            'siteUrl' => $this->defaults->siteUrl,
            'noIndex' => $this->noIndex,
            'twitter' => $this->defaults->twitter,
            'facebookAppId' => $this->defaults->facebookAppId,
            'profiles' => $this->defaults->profiles,
        ];
    }

    /**
     * The icon `<link>` tags of the site, each `{rel, href}` with `type`
     * and `sizes` where they are known, as plain text like the page's
     * `links`: `icon` for the favicon (its type is `image/svg+xml` or
     * `image/png`), and `apple-touch-icon` for the iPhone icon, or, when
     * there is none, from a PNG favicon that is square and at least 180
     * pixels wide. An SVG
     * favicon has no iPhone icon of its own to derive one from. Empty
     * without a favicon or an iPhone icon.
     *
     * @param  callable(string): mixed  $asset
     * @return list<array<string, string>>
     */
    private function icons(callable $asset): array
    {
        $favicon = $this->defaults->favicon === null ? null : self::icon($asset($this->defaults->favicon));
        $touch = $this->defaults->appleTouchIcon === null ? null : self::icon($asset($this->defaults->appleTouchIcon));
        [$width, $height] = array_map(intval(...), explode('x', ($favicon['sizes'] ?? '') . 'x'));
        $touch ??= $favicon !== null && $favicon['type'] === 'image/png' && $width === $height && $width >= IconRules::APPLE_TOUCH_ICON_MIN ? $favicon : null;

        return [
            ...($favicon === null ? [] : [['rel' => 'icon', ...$favicon]]),
            ...($touch === null ? [] : [['rel' => 'apple-touch-icon', ...$touch]]),
        ];
    }

    /**
     * An icon asset as the `type`, `sizes` (a bitmap's, in pixels), and
     * `href` of a link; null when the asset is gone or has no address.
     *
     * @return array{type: string, href: string, sizes?: string}|null
     */
    private static function icon(mixed $asset): ?array
    {
        if (! is_array($asset) || ! is_string($asset['mime'] ?? null) || ! is_string($asset['url'] ?? null)) {
            return null;
        }

        $sized = $asset['mime'] !== SvgSanitizer::MIME && is_int($asset['width'] ?? null) && is_int($asset['height'] ?? null);

        return [
            'type' => $asset['mime'],
            ...($sized ? ['sizes' => "{$asset['width']}x{$asset['height']}"] : []),
            'href' => $asset['url'],
        ];
    }

    /**
     * An SEO field's value as sites read it: its parts, the image as an
     * asset, and `meta`. `$fallback` holds what the model's SEO fallback
     * fields say in this language (its image an asset sites may share).
     *
     * @param  string|null  $recordTitle  the record's title in this language
     * @param  callable(string): mixed  $asset
     * @param  list<string>  $locales  the languages of the record that sites read
     * @return array<string, mixed>
     */
    public function page(SeoValue $value, ?string $recordTitle, callable $asset, array $locales, SeoValue $fallback = new SeoValue()): array
    {
        $image = $value->image === null ? null : $asset($value->image);
        $shared = $image ?? ($fallback->image === null ? null : $asset($fallback->image));

        return [
            'title' => $value->title,
            'description' => $value->description,
            'image' => $image,
            'noIndex' => $value->noIndex,
            'canonical' => $value->canonical,
            'twitterCard' => $value->twitterCard,
            'meta' => $this->meta($value, $fallback, $recordTitle, $shared ?? ($this->own->image === null ? null : $asset($this->own->image)), $locales),
        ];
    }

    /**
     * @param  list<string>  $locales
     * @return array<string, mixed>
     */
    private function meta(SeoValue $value, SeoValue $fallback, ?string $recordTitle, mixed $image, array $locales): array
    {
        $base = $value->title ?? $fallback->title ?? $recordTitle;
        $suffix = $this->own->titleSuffix ?? '';
        $title = $base === null ? $this->own->title ?? $this->own->siteName : (str_ends_with($base, $suffix) ? $base : $base . $suffix);
        $image = is_array($image) ? $image : null;
        $noIndex = $this->noIndex || $value->noIndex;
        $canonical = $value->canonical;
        $card = $value->twitterCard ?? ($image === null ? 'summary' : 'summary_large_image');
        $description = $value->description ?? $fallback->description ?? $this->own->description;

        return [
            'title' => $title,
            'description' => $description,
            'image' => $image,
            'noIndex' => $noIndex,
            'canonical' => $canonical,
            'locale' => $this->locale,
            'twitterCard' => $card,
            'tags' => $this->tags($base ?? $title, $description, $image, $noIndex, $canonical, $locales, $card),
            'links' => $canonical === null ? [] : [['rel' => 'canonical', 'href' => $canonical]],
        ];
    }

    /**
     * The `<meta>` tags of a page, as `{name, content}` or `{property,
     * content}`, ready for `useHead()` and the like. Shared titles leave
     * the suffix out, since sharing cards show the site's name apart.
     *
     * @param  array<mixed>|null  $image
     * @param  list<string>  $locales  the languages of the page
     * @return list<array<string, string>>
     */
    private function tags(?string $title, ?string $description, ?array $image, bool $noIndex, ?string $canonical, array $locales, string $card): array
    {
        $tags = [
            ['name', 'description', $description],
            ['name', 'robots', $noIndex ? 'noindex' : null],
            ['property', 'og:type', 'website'],
            ['property', 'og:title', $title],
            ['property', 'og:description', $description],
            ['property', 'og:url', $canonical],
            ['property', 'og:site_name', $this->own->siteName],
            ['property', 'og:locale', self::openGraphLocale($this->locale)],
        ];

        foreach ($locales as $locale) {
            if ($locale !== $this->locale) {
                $tags[] = ['property', 'og:locale:alternate', self::openGraphLocale($locale)];
            }
        }

        $tags = [
            ...$tags,
            ['property', 'og:image', self::text($image['url'] ?? null)],
            ['property', 'og:image:width', self::text($image['width'] ?? null)],
            ['property', 'og:image:height', self::text($image['height'] ?? null)],
            ['property', 'og:image:alt', self::text($image['alt'] ?? null)],
            ['name', 'twitter:card', $card],
            ['name', 'twitter:site', $this->defaults->twitter],
            ['property', 'fb:app_id', $this->defaults->facebookAppId],
        ];

        return array_values(array_map(
            static fn(array $tag): array => [$tag[0] => $tag[1], 'content' => (string) $tag[2]],
            array_filter($tags, static fn(array $tag): bool => $tag[2] !== null && $tag[2] !== ''),
        ));
    }

    /**
     * A language code as Open Graph writes it: `pt_BR` for `pt-BR`.
     */
    private static function openGraphLocale(string $code): string
    {
        return str_replace('-', '_', $code);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }
}
