<?php

declare(strict_types=1);

namespace Croon\Previews;

use Croon\Seo\WebAddress;

/**
 * The address of a site's preview route, and the link that opens a preview
 * there: the route's address with the record to show and the credential
 * that reads its drafts as query parameters, so the site's own routes
 * decide which page shows it.
 */
final class PreviewEntry
{
    /**
     * An absolute `http` or `https` address without a fragment, which a
     * link's parameters would follow.
     */
    public static function isValid(mixed $value): bool
    {
        return is_string($value) && WebAddress::isValid($value) && parse_url($value, PHP_URL_FRAGMENT) === null;
    }

    /**
     * @param  array<string, string|null>  $parameters  left out when null
     */
    public static function link(string $entryUrl, array $parameters): string
    {
        $query = http_build_query(array_filter($parameters, is_string(...)), arg_separator: '&', encoding_type: PHP_QUERY_RFC3986);

        return $entryUrl . (str_contains($entryUrl, '?') ? '&' : '?') . $query;
    }
}
