<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Field;

/**
 * Rewrites the values of a field for another field type, such as a single
 * line of text into a slug. Each converter offers the targets it handles for
 * a field and converts one stored value at a time (one language of one
 * version of a record). The core and packages add converters by
 * implementing this interface and registering them through
 * `Croon\Extension\Registry`. Part of the extension contract.
 */
interface Converter
{
    /**
     * The types `$field` can become through this converter, with the
     * settings that fix the kind of value (a long text's format).
     *
     * @return list<ConversionTarget>
     */
    public function targets(Field $field): array;

    /**
     * One value of `$from` as a value of `$to`. The caller checks the result
     * against the target type and clears it if the type refuses it.
     */
    public function convert(mixed $value, Field $from, Field $to, RecordModels $records): ConvertedValue;
}
