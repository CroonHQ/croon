<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type whose site types (`TypedForSites`) use TypeScript types of
 * its own, such as the nodes of a document: every file generated for a
 * project declares them once, after the types every project shares, while
 * the type is registered. Part of the extension contract (see
 * https://croon.dev/docs/extensions).
 */
interface DeclaresSiteTypes extends TypedForSites
{
    /**
     * TypeScript declarations, exported, whose names end in none of
     * `Record`, `Block`, or `Expanded`, which the names made from models
     * do.
     */
    public function siteDeclarations(): string;
}
