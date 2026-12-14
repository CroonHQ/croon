<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Auth\Actor;
use Croon\Schema\Field;
use Croon\Schema\Model;

/**
 * Refuses a change to a record by who makes it and what it changes, such
 * as values in a language the actor's role does not edit. Content
 * operations ask every registered rule, and a change any of them refuses
 * is answered with `forbidden` on what it touches. Part of the extension
 * contract (see https://croon.dev/docs/extensions).
 */
interface RecordWriteRule
{
    /**
     * Whether `$actor` may change the values of `$field` in a record of
     * `$model`: those of `$locale`, or with null, the values every
     * language shares. A field inside blocks is asked about with its
     * block model, and `$locale` of the record's value that holds it.
     */
    public function allowsValue(Actor $actor, Model $model, Field $field, ?string $locale): bool;

    /**
     * Whether `$actor` may add `$locale` to a record of `$model` or remove
     * it; null asks about following every language of the project.
     */
    public function allowsLocale(Actor $actor, Model $model, ?string $locale): bool;
}
