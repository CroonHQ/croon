<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

/**
 * One edit of `records.patch`: the text `find`, which must occur exactly
 * once, replaced with `replace` in the value at `path` (the API name of a
 * field of the record, then, inside its value, list positions and the API
 * names of fields inside blocks), in `locale` for a translated field.
 */
final readonly class TextEdit
{
    /**
     * @param  non-empty-list<string>  $path
     */
    public function __construct(
        public array $path,
        public ?string $locale,
        public string $find,
        public string $replace,
    ) {}
}
