<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type that says, as a TypeScript type, what sites read from the
 * Content API for its values, so the types generated for a project
 * (`Croon\Content\TypeScript\SiteTypes`) cover its fields. A type without
 * it is typed `unknown`.
 */
interface TypedForSites
{
    /**
     * The TypeScript type of one value as sites read it: the value of the
     * field, or one item of it for a field that holds a list
     * (`ServesList`). It never covers the empty field; the generator adds
     * `null` or the list around it as the Content API does. It may use the
     * types every generated file declares (`Asset`, `Seo`, and the like).
     *
     * @param  array<string, mixed>  $settings  normalized settings
     */
    public function siteType(array $settings, SiteTypeNames $names): string;
}
