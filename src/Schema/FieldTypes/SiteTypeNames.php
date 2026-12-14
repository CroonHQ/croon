<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * What the generated TypeScript types call the models of a project, for
 * the field types whose values hold records or blocks (`TypedForSites`).
 * Each answer is a type that stands alone: a name, a union of them, or
 * `never` when none of the models exists.
 */
interface SiteTypeNames
{
    /**
     * The type of a record of any of these models.
     *
     * @param  list<string>  $modelIds
     */
    public function records(array $modelIds): string;

    /**
     * The type of a block of any of these block models.
     *
     * @param  list<string>  $modelIds
     */
    public function blocks(array $modelIds): string;

    /**
     * The API names of these models, as text literals.
     *
     * @param  list<string>  $modelIds
     */
    public function apiNames(array $modelIds): string;
}
