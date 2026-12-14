<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type that can tell the value of a copy from the original's, so
 * a duplicated record (`Croon\Content\RecordCopy`) keeps a value in a
 * `unique` field instead of losing it: `about` becomes `about-copy`. A
 * unique field of a type without it starts empty in the copy.
 */
interface NamesCopies
{
    /**
     * The value of the `$number`th copy of `$value`, from 1: each number
     * gives another value, such as `about-copy`, then `about-copy-2`.
     */
    public function copyOf(mixed $value, int $number): mixed;
}
