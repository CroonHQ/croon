<?php

declare(strict_types=1);

namespace Croon\Seo;

use Croon\Config\Environment;

/**
 * The project's SEO defaults, kept in the database with the other project
 * settings: per content language, the site's name, title suffix, and the
 * fallback title, description, and sharing image (`SeoLocaleDefaults`);
 * and for the whole site, the favicon (a PNG or SVG image asset), the
 * optional iPhone icon (`appleTouchIcon`, a PNG image asset, for sites
 * whose favicon is an SVG), the site's
 * address, the social accounts (an X handle, a Facebook
 * app ID, and profile addresses), and whether search engines may index
 * it in production (`noIndex`: true hides it; false or null, the default,
 * lets them). Outside production the site is always hidden, whatever is
 * stored, so a database copied to a staging or development installation
 * never gets it indexed.
 */
final readonly class SeoDefaults
{
    public const int PROFILES_MAX = 20;

    public const string TWITTER_PATTERN = '/^@[A-Za-z0-9_]{1,15}$/';

    public const string FACEBOOK_APP_ID_PATTERN = '/^[0-9]{1,20}$/';

    /**
     * @param  array<string, SeoLocaleDefaults>  $locales  by language code
     * @param  list<string>  $profiles
     */
    public function __construct(
        public array $locales = [],
        public ?string $favicon = null,
        public ?string $appleTouchIcon = null,
        public ?string $siteUrl = null,
        public ?bool $noIndex = null,
        public ?string $twitter = null,
        public ?string $facebookAppId = null,
        public array $profiles = [],
    ) {}

    /**
     * Stored defaults, read leniently: a part that is not what it should
     * be has its default.
     */
    public static function fromStored(mixed $data): self
    {
        $data = is_array($data) ? $data : [];
        $string = static fn(string $key, ?string $pattern = null): ?string => is_string($data[$key] ?? null)
            && $data[$key] !== ''
            && ($pattern === null || preg_match($pattern, $data[$key]) === 1) ? $data[$key] : null;
        $locales = [];

        foreach (is_array($data['locales'] ?? null) ? $data['locales'] : [] as $code => $defaults) {
            $locales[(string) $code] = SeoLocaleDefaults::fromStored($defaults);
        }

        $noIndex = $data['noIndex'] ?? null;
        $siteUrl = $string('siteUrl');

        return new self(
            $locales,
            $string('favicon'),
            $string('appleTouchIcon'),
            WebAddress::isValid($siteUrl) ? $siteUrl : null,
            is_bool($noIndex) ? $noIndex : null,
            $string('twitter', self::TWITTER_PATTERN),
            $string('facebookAppId', self::FACEBOOK_APP_ID_PATTERN),
            array_values(array_filter(
                is_array($data['profiles'] ?? null) ? $data['profiles'] : [],
                static fn(mixed $profile): bool => is_string($profile) && WebAddress::isValid($profile),
            )),
        );
    }

    /**
     * The defaults of one language, each part left empty there taken from
     * the primary language.
     */
    public function forLocale(string $locale, string $primaryLocale): SeoLocaleDefaults
    {
        $own = $this->locales[$locale] ?? new SeoLocaleDefaults();

        return $locale === $primaryLocale ? $own : $own->orElse($this->locales[$primaryLocale] ?? new SeoLocaleDefaults());
    }

    /**
     * Whether search engines must keep the whole site out of their
     * results: always outside production, and in production as set.
     */
    public function noIndexIn(Environment $environment): bool
    {
        return $environment !== Environment::Production || $this->noIndex === true;
    }

    /**
     * Every asset the defaults use: the favicon, the iPhone icon, and each
     * language's sharing image.
     *
     * @return list<string>
     */
    public function assetIds(): array
    {
        $ids = [$this->favicon, $this->appleTouchIcon];

        foreach ($this->locales as $defaults) {
            $ids[] = $defaults->image;
        }

        return array_values(array_unique(array_filter($ids, is_string(...))));
    }

    /**
     * Where the defaults use an asset: `favicon`, `appleTouchIcon`, or `locales.ca.image`.
     *
     * @return list<string>
     */
    public function placesOf(string $assetId): array
    {
        $places = [
            ...($this->favicon === $assetId ? ['favicon'] : []),
            ...($this->appleTouchIcon === $assetId ? ['appleTouchIcon'] : []),
        ];

        foreach ($this->locales as $code => $defaults) {
            if ($defaults->image === $assetId) {
                $places[] = "locales.{$code}.image";
            }
        }

        return $places;
    }

    /**
     * As stored and as the admin API returns them; languages without any
     * default are left out.
     *
     * @return array{locales: array<string, array<string, string>>, favicon: string|null, appleTouchIcon: string|null, siteUrl: string|null, noIndex: bool|null, twitter: string|null, facebookAppId: string|null, profiles: list<string>}
     */
    public function toArray(): array
    {
        return [
            'locales' => array_map(
                static fn(SeoLocaleDefaults $defaults): array => $defaults->toArray(),
                array_filter($this->locales, static fn(SeoLocaleDefaults $defaults): bool => ! $defaults->isEmpty()),
            ),
            'favicon' => $this->favicon,
            'appleTouchIcon' => $this->appleTouchIcon,
            'siteUrl' => $this->siteUrl,
            'noIndex' => $this->noIndex,
            'twitter' => $this->twitter,
            'facebookAppId' => $this->facebookAppId,
            'profiles' => $this->profiles,
        ];
    }
}
