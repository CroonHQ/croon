<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;

/**
 * A field type that can make up a value for its fields, so sample
 * records (`Croon\Content\Samples\SampleValues`) fill them: a title, a
 * date, a few blocks. A field of a type without it stays empty in
 * sample records.
 */
interface MakesSamples
{
    /**
     * A sample value for `$field`, as `records.create` takes it, which
     * its settings and its `length` and `range` validations accept; or
     * null when none can be made here, such as an image while the media
     * library has none the field accepts. What it needs beyond the field
     * (words, records to point at, assets, blocks) it asks `$source` for.
     */
    public function sample(Field $field, SampleSource $source): mixed;
}
