<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Schema\Condition;
use Croon\Schema\Field;
use Croon\Schema\Model;
use Croon\Schema\Section;

/**
 * Interprets the conditions of fields and layout groups: which
 * controlling fields and values make sense, and whether a record's
 * values show what a condition controls. The core stores conditions and
 * checks their shape and references; without an interpreter it never
 * reads them, and every field shows and is checked. At most one package
 * registers it. Part of the extension contract (see https://croon.dev/docs/extensions).
 */
interface FieldConditions
{
    /**
     * What is wrong with `$condition` of `$target` (a field of `$model`, or
     * one of its layout groups), as error codes keyed by the path inside
     * the condition: `''` for the condition itself, `field`, or
     * `values.0`. Empty when it is valid. The core has already checked
     * that its field is another field of the model and that following
     * controllers never leads back to the target.
     *
     * @return array<string, string>
     */
    public function check(Condition $condition, Model $model, Field|Section $target): array;

    /**
     * Whether `$condition` shows what it controls, given the stored values
     * of a record or block of `$model` keyed by field ID (a translated
     * value is an object by language). `$locale` is the language being
     * worked out, or null for values every language shares. The core never
     * asks about a condition whose controlling field has a type no loaded
     * package provides: that condition shows what it controls. The server
     * asks about a group's condition once per field inside it, with that
     * field's language (null for a shared one), while the panel works it
     * out once for the group, so `check()` must refuse a group that mixes
     * shared fields with a translated controller.
     *
     * @param  array<string, mixed>  $values
     */
    public function shows(Condition $condition, Model $model, array $values, ?string $locale): bool;
}
