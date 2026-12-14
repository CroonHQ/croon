<?php

declare(strict_types=1);

namespace Croon\Support;

/**
 * Checks on decoded JSON lists.
 */
final class Lists
{
    /**
     * The value as a list of distinct strings, or null when it is anything
     * else (not a list, a non-string item, or a duplicate).
     *
     * @return list<string>|null
     */
    public static function uniqueStrings(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        $strings = array_values(array_filter($value, is_string(...)));

        return count($strings) === count($value) && count(array_unique($strings)) === count($strings) ? $strings : null;
    }
}
