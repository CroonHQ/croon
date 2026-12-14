<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * Index behaviour of types whose values are strings, or lists of strings,
 * compared as text.
 */
trait IndexesAsText
{
    public function indexKind(): IndexKind
    {
        return IndexKind::Text;
    }

    public function index(mixed $value, array $settings): array
    {
        $items = is_array($value) ? $value : [$value];

        return array_values(array_map(
            static fn(string $item): IndexValue => IndexValue::text($item),
            array_filter($items, is_string(...)),
        ));
    }

    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return IndexValue::text($value);
    }
}
