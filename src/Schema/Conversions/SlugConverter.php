<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Field;
use Croon\Support\Slugifier;

/**
 * Text into a slug, made as the panel makes slugs: lowercase, accents
 * dropped, other characters as single hyphens (`Hello, Món!` becomes
 * `hello-mon`). Text with no letters or digits is cleared.
 */
final readonly class SlugConverter implements Converter
{
    public function __construct(private Slugifier $slugifier = new Slugifier()) {}

    public function targets(Field $field): array
    {
        return $field->type === 'text' ? [new ConversionTarget('slug')] : [];
    }

    public function convert(mixed $value, Field $from, Field $to, RecordModels $records): ConvertedValue
    {
        return ConvertedValue::compared($value, is_string($value) ? $this->slugifier->slug($value) : null);
    }
}
