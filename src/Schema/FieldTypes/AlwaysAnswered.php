<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type whose fields always hold an answer, such as a yes or no,
 * which is no until someone says yes: its editor has no way to show "not
 * answered", so `required` does not apply (`required: unsupported`; a
 * schema file that sets it is read as written but asks for no value), and
 * a field of it without a default starts new records and blocks at
 * `startingValue()` (see `FieldTypes::requires()` and
 * `FieldTypes::startingValue()`). Part of the extension contract (see
 * https://croon.dev/docs/extensions).
 */
interface AlwaysAnswered
{
    /**
     * The value a field of the type holds until someone answers it, which
     * the type's `validate()` accepts.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     */
    public function startingValue(array $settings): mixed;
}
