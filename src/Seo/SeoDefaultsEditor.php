<?php

declare(strict_types=1);

namespace Croon\Seo;

use Croon\Media\AssetKind;
use Croon\Media\AssetRepository;
use Croon\Project\ProjectSettingsRepository;
use Croon\Schema\FieldTypes\SeoType;
use Croon\Schema\Schema;
use Croon\Validation\ValidationFailed;

/**
 * Changes the project's SEO defaults. Keys left out keep their value;
 * `locales` changes only the languages it names (null removes one). Texts are trimmed and kept on one line, and an
 * empty one is no value. Assets newly chosen must exist and be images
 * (the favicon a PNG or a square SVG, the iPhone icon a square PNG of at
 * least 180 pixels: `IconRules`). Who
 * may change them is decided by the operation.
 */
final readonly class SeoDefaultsEditor
{
    public const array KEYS = ['locales', 'favicon', 'appleTouchIcon', 'siteUrl', 'noIndex', 'twitter', 'facebookAppId', 'profiles'];

    private const array LOCALE_KEYS = ['siteName', 'titleSuffix', 'title', 'description', 'image'];

    private const string ASSET_ID = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/';

    public function __construct(
        private ProjectSettingsRepository $settings,
        private AssetRepository $assets,
    ) {}

    public function get(): SeoDefaults
    {
        return $this->settings->seoDefaults();
    }

    /**
     * @param  array<mixed>  $input  keys of `KEYS` only, checked by the operation
     *
     * @throws ValidationFailed keyed by place, such as `locales.ca.title`
     */
    public function update(array $input, Schema $schema, string $actorId): SeoDefaults
    {
        $before = $this->settings->seoDefaults();
        $errors = [];
        $has = static fn(string $key): bool => array_key_exists($key, $input);
        $twitter = $has('twitter') ? self::optionalText($input['twitter'], 'twitter', 16, $errors) : $before->twitter;

        if ($twitter !== null && ! str_starts_with($twitter, '@')) {
            $twitter = '@' . $twitter;
        }

        if ($twitter !== null && preg_match(SeoDefaults::TWITTER_PATTERN, $twitter) !== 1) {
            $errors['twitter'] = 'invalid';
        }

        $facebook = $has('facebookAppId') ? self::optionalText($input['facebookAppId'], 'facebookAppId', 20, $errors) : $before->facebookAppId;

        if ($facebook !== null && preg_match(SeoDefaults::FACEBOOK_APP_ID_PATTERN, $facebook) !== 1) {
            $errors['facebookAppId'] = 'invalid';
        }

        $noIndex = $has('noIndex') ? $input['noIndex'] : $before->noIndex;

        if (! is_bool($noIndex) && $noIndex !== null) {
            $errors['noIndex'] = 'invalid';
        }

        $after = new SeoDefaults(
            $has('locales') ? $this->locales($input['locales'], $before, $schema, $errors) : $before->locales,
            $has('favicon') ? $this->icon($input['favicon'], 'favicon', $before->favicon, IconRules::favicon(...), $errors) : $before->favicon,
            $has('appleTouchIcon') ? $this->icon($input['appleTouchIcon'], 'appleTouchIcon', $before->appleTouchIcon, IconRules::appleTouchIcon(...), $errors) : $before->appleTouchIcon,
            $has('siteUrl') ? self::siteUrl($input['siteUrl'], $errors) : $before->siteUrl,
            is_bool($noIndex) ? $noIndex : null,
            $twitter,
            $facebook,
            $has('profiles') ? self::profiles($input['profiles'], $errors) : $before->profiles,
        );

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        $this->settings->saveSeoDefaults($after, $actorId);

        return $after;
    }

    /**
     * @param  array<string, string>  $errors
     * @return array<string, SeoLocaleDefaults>
     */
    private function locales(mixed $input, SeoDefaults $before, Schema $schema, array &$errors): array
    {
        if (! is_array($input) || ($input !== [] && array_is_list($input))) {
            $errors['locales'] = 'invalid';

            return $before->locales;
        }

        $locales = $before->locales;

        foreach ($input as $code => $sent) {
            $key = "locales.{$code}";
            $code = (string) $code;

            if ($schema->locale($code) === null) {
                $errors[$key] = 'unknown_locale';
            } elseif ($sent === null) {
                unset($locales[$code]);
            } elseif (! is_array($sent) || ($sent !== [] && array_is_list($sent))) {
                $errors[$key] = 'invalid';
            } else {
                $locales[$code] = $this->localeDefaults($sent, $locales[$code] ?? new SeoLocaleDefaults(), $key, $errors);
            }
        }

        // In the project's order of languages.
        return array_filter(array_merge(array_fill_keys($schema->localeCodes(), null), $locales), static fn(?SeoLocaleDefaults $defaults): bool => $defaults !== null);
    }

    /**
     * @param  array<mixed>  $sent
     * @param  array<string, string>  $errors
     */
    private function localeDefaults(array $sent, SeoLocaleDefaults $before, string $key, array &$errors): SeoLocaleDefaults
    {
        foreach (array_keys($sent) as $name) {
            if (! in_array($name, self::LOCALE_KEYS, true)) {
                $errors["{$key}.{$name}"] = 'unknown';
            }
        }

        $image = self::optionalText($sent['image'] ?? null, "{$key}.image", 36, $errors);

        if ($image !== null && $image !== $before->image) {
            $this->checkImage($image, "{$key}.image", null, $errors);
        }

        return new SeoLocaleDefaults(
            self::optionalText($sent['siteName'] ?? null, "{$key}.siteName", SeoLocaleDefaults::SITE_NAME_MAX_LENGTH, $errors),
            self::optionalText($sent['titleSuffix'] ?? null, "{$key}.titleSuffix", SeoLocaleDefaults::TITLE_SUFFIX_MAX_LENGTH, $errors, trim: false),
            self::optionalText($sent['title'] ?? null, "{$key}.title", SeoValue::TITLE_MAX_LENGTH, $errors),
            self::optionalText($sent['description'] ?? null, "{$key}.description", SeoValue::DESCRIPTION_MAX_LENGTH, $errors),
            $image,
        );
    }

    /**
     * @param  callable(string, ?int, ?int): ?string  $rule
     * @param  array<string, string>  $errors
     */
    private function icon(mixed $input, string $key, ?string $before, callable $rule, array &$errors): ?string
    {
        $icon = self::optionalText($input, $key, 36, $errors);

        if ($icon !== null && $icon !== $before) {
            $this->checkImage($icon, $key, $rule, $errors);
        }

        return $icon;
    }

    /**
     * Refuses an asset that does not exist (`invalid_reference`) or is not
     * an image (`kind_not_allowed`); for an icon, one its `$icon` rule
     * refuses (`unsupported_type`, `not_square`, `too_small`); and for a
     * sharing image, an SVG, which social networks do not show
     * (`unsupported_type`).
     *
     * @param  (callable(string, ?int, ?int): ?string)|null  $icon
     * @param  array<string, string>  $errors
     */
    private function checkImage(string $id, string $key, ?callable $icon, array &$errors): void
    {
        $asset = preg_match(self::ASSET_ID, $id) === 1 ? $this->assets->find($id) : null;

        $error = match (true) {
            preg_match(self::ASSET_ID, $id) !== 1 => 'invalid',
            $asset === null => 'invalid_reference',
            $asset->kind !== AssetKind::Image => 'kind_not_allowed',
            $icon !== null => $icon($asset->mime, $asset->width, $asset->height),
            in_array($asset->mime, SeoType::REFUSED_IMAGE_TYPES, true) => 'unsupported_type',
            default => null,
        };

        if ($error !== null) {
            $errors[$key] = $error;
        }
    }

    /**
     * The site's address without a trailing slash, or null for none.
     *
     * @param  array<string, string>  $errors
     */
    private static function siteUrl(mixed $input, array &$errors): ?string
    {
        $url = self::optionalText($input, 'siteUrl', WebAddress::MAX_LENGTH, $errors);

        if ($url !== null && (! WebAddress::isValid($url) || parse_url($url, PHP_URL_QUERY) !== null || parse_url($url, PHP_URL_FRAGMENT) !== null)) {
            $errors['siteUrl'] = 'invalid';
        }

        return $url === null ? null : rtrim($url, '/');
    }

    /**
     * @param  array<string, string>  $errors
     * @return list<string>
     */
    private static function profiles(mixed $input, array &$errors): array
    {
        if (! is_array($input) || ! array_is_list($input)) {
            $errors['profiles'] = 'invalid';

            return [];
        }

        if (count($input) > SeoDefaults::PROFILES_MAX) {
            $errors['profiles'] = 'too_many';
        }

        $profiles = [];

        foreach ($input as $index => $profile) {
            $profile = is_string($profile) ? trim($profile) : $profile;

            if (! WebAddress::isValid($profile) || ! is_string($profile)) {
                $errors["profiles.{$index}"] = 'invalid';
            } elseif (in_array($profile, $profiles, true)) {
                $errors["profiles.{$index}"] = 'duplicate';
            } else {
                $profiles[] = $profile;
            }
        }

        return $profiles;
    }

    /**
     * Trimmed text on one line, or null for none (null or empty); `too_long`
     * past `$maxLength` characters, `invalid` when it is not text.
     *
     * @param  array<string, string>  $errors
     */
    private static function optionalText(mixed $value, string $key, int $maxLength, array &$errors, bool $trim = true): ?string
    {
        if ($value !== null && ! is_string($value)) {
            $errors[$key] = 'invalid';

            return null;
        }

        $text = (string) preg_replace('/\s*\R\s*/u', ' ', $value ?? '');
        $text = $trim ? trim($text) : $text;

        if (mb_strlen($text) > $maxLength) {
            $errors[$key] = 'too_long';
        }

        return trim($text) === '' ? null : $text;
    }
}
