<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Seo\SeoValue;

/**
 * A field type whose value describes the record's page to search engines
 * and to sites that share it (the `seo` type). The Content API serves such
 * a field, even an empty one, with the `meta` a page renders as tags,
 * computed with the record and the project's SEO defaults
 * (`Croon\Seo\SeoPresenter`).
 */
interface DescribesPage
{
    /**
     * What a stored value (null for none) says about the page.
     */
    public function page(mixed $value): SeoValue;
}
