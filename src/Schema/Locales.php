<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * Reads lists of content languages, the primary one first. Each entry is an
 * object (`{"code": "ca", "name": "Català", "status": "public"}`); schema
 * files may also list a bare code, which stands for a public language named
 * after its code.
 */
final class Locales
{
    public const string PATTERN = '/^[a-z]{2,3}(-[A-Z][a-z]{3})?(-[A-Z]{2})?$/D';

    public const int MAXIMUM = 20;

    public const int NAME_MAX_LENGTH = 50;

    /**
     * The value as a list of languages, or null when it is not one: an entry
     * is malformed, a code repeats, or the primary language is hidden.
     *
     * @return non-empty-list<Locale>|null
     */
    public static function parse(mixed $value, bool $allowBareCodes = false): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > self::MAXIMUM) {
            return null;
        }

        $locales = [];

        foreach ($value as $entry) {
            $locale = is_string($entry) && $allowBareCodes ? new Locale($entry, $entry) : self::entry($entry);

            if ($locale === null || preg_match(self::PATTERN, $locale->code) !== 1 || isset($locales[$locale->code])) {
                return null;
            }

            $locales[$locale->code] = $locale;
        }

        $locales = array_values($locales);

        return $locales[0]->isPublic() ? $locales : null;
    }

    private static function entry(mixed $entry): ?Locale
    {
        if (! is_array($entry) || array_diff(array_keys($entry), ['code', 'name', 'status']) !== []) {
            return null;
        }

        $code = $entry['code'] ?? null;
        $name = is_string($entry['name'] ?? null) ? trim($entry['name']) : '';
        $status = LocaleStatus::tryFrom(is_string($entry['status'] ?? null) ? $entry['status'] : '');

        // Names reach public language switchers: one line of visible text.
        if (! is_string($code) || $name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH || preg_match('/\p{C}/u', $name) !== 0 || $status === null) {
            return null;
        }

        return new Locale($code, $name, $status);
    }
}
