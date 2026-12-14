<?php

declare(strict_types=1);

namespace Croon\Operations;

use RuntimeException;

/**
 * Query parameters the Content API would refuse, with one error code per
 * parameter (`filter.price` => `invalid`). The admin API answers 400, as
 * the Content API does, rather than the 422 of other invalid input, so a
 * query tried in the panel fails exactly as it would on a site.
 */
final class InvalidQuery extends RuntimeException
{
    /**
     * @param  array<string, string>  $errors
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('Some query parameters are invalid.');
    }
}
