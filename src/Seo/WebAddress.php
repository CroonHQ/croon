<?php

declare(strict_types=1);

namespace Croon\Seo;

/**
 * Absolute `http` or `https` addresses, as SEO values and defaults take
 * them: canonical addresses, the site's address, and social profiles.
 * Only the characters RFC 3986
 * allows in a URI are accepted (anything else must be percent-encoded),
 * so an address never carries quotes, angle brackets, spaces, or control
 * characters into the tags a site renders.
 */
final class WebAddress
{
    public const int MAX_LENGTH = 2048;

    /** Unreserved characters, delimiters, and `%` for percent-encoded ones. */
    public const string URI_CHARACTERS = "A-Za-z0-9\\-._~:\\/?#\\[\\]@!$&'()*+,;=%";

    public static function isValid(mixed $value): bool
    {
        return is_string($value)
            && strlen($value) <= self::MAX_LENGTH
            && preg_match('/^[' . self::URI_CHARACTERS . ']+$/D', $value) === 1
            && filter_var($value, FILTER_VALIDATE_URL) !== false
            && in_array(parse_url($value, PHP_URL_SCHEME), ['http', 'https'], true);
    }
}
