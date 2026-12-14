<?php

declare(strict_types=1);

namespace Croon\Operations\ContentApi;

/**
 * Validated input of `contentApi.query`.
 */
final readonly class QueryContentInput
{
    /**
     * @param  string  $model  the model's API name, as in the Content API's address
     * @param  string  $query  the Content API query string, without `?`
     */
    public function __construct(
        public string $model,
        public string $query,
    ) {}
}
