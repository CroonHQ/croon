<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Schema\Schema;

/**
 * The languages of a record, as each of its versions stores them: null when
 * the record follows every language of the project (current and future
 * ones), or an explicit list of language codes. Lists are read against the
 * project's languages: a language removed from the project is left out,
 * the rest follow the project's order, and a list left with no language
 * means the record follows every language again, so a record never ends
 * with none.
 */
final class RecordLocales
{
    /**
     * A stored list in project order, without languages the project no
     * longer has; null when the record follows every language, or when no
     * language of its list is left.
     *
     * @param  list<string>|null  $stored
     * @return non-empty-list<string>|null
     */
    public static function resolve(?array $stored, Schema $schema): ?array
    {
        if ($stored === null) {
            return null;
        }

        $codes = array_values(array_filter($schema->localeCodes(), static fn(string $code): bool => in_array($code, $stored, true)));

        return $codes === [] ? null : $codes;
    }

    /**
     * The codes of the languages the record is written in, in project order.
     *
     * @param  list<string>|null  $stored
     * @return non-empty-list<string>
     */
    public static function codes(?array $stored, Schema $schema): array
    {
        return self::resolve($stored, $schema) ?? $schema->localeCodes();
    }

    /**
     * Whether a record with `$stored` languages is available in `$code`,
     * which may be a language the project does not have yet.
     *
     * @param  list<string>|null  $stored
     */
    public static function includes(?array $stored, string $code, Schema $schema): bool
    {
        return self::resolve($stored, $schema) === null || in_array($code, $stored ?? [], true);
    }

    /**
     * The language a value falls back to when it is empty in the one asked
     * for: the primary language, only while the record is written in it.
     *
     * @param  list<string>|null  $stored
     */
    public static function fallback(?array $stored, Schema $schema): ?string
    {
        $primary = $schema->primaryLocale();

        return in_array($primary, self::codes($stored, $schema), true) ? $primary : null;
    }
}
