<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\FieldTypes;

/**
 * Between single-line types that hold text as it is: text, email, and URL
 * become each other, and a slug becomes text. A value the target refuses
 * (text that is not an email address) is cleared.
 */
final readonly class TextConverter implements Converter
{
    /** Targets of each source type. */
    private const array TARGETS = [
        'text' => ['email', 'url'],
        'email' => ['text', 'url'],
        'url' => ['text', 'email'],
        'slug' => ['text'],
    ];

    public function __construct(private FieldTypes $types) {}

    public function targets(Field $field): array
    {
        return array_map(static fn(string $type): ConversionTarget => new ConversionTarget($type), self::TARGETS[$field->type] ?? []);
    }

    public function convert(mixed $value, Field $from, Field $to, RecordModels $records): ConvertedValue
    {
        $type = $this->types->find($to->type);

        return $type instanceof FieldType && $type->validate($value, $to->settings) === null
            ? ConvertedValue::kept($value)
            : ConvertedValue::cleared();
    }
}
