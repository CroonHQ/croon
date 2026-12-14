<?php

declare(strict_types=1);

namespace Croon\Schema\Validations;

use Croon\Schema\FieldTypes\FieldType;
use Croon\Support\Lists;
use Croon\Validation\ValidationFailed;

/**
 * Only the listed values are accepted (`values`): a list of distinct,
 * non-empty texts, each a valid value of the field.
 */
final readonly class AllowedValues implements Validation
{
    public function name(): string
    {
        return 'values';
    }

    /**
     * @return non-empty-list<string>
     */
    public function normalize(mixed $config, FieldType $type, array $settings): array
    {
        $values = Lists::uniqueStrings($config) ?? [];

        if ($values === [] || in_array('', $values, true)) {
            throw new ValidationFailed(['values' => 'invalid']);
        }

        foreach ($values as $value) {
            if ($type->validate($value, $settings) !== null) {
                throw new ValidationFailed(['values' => 'invalid']);
            }
        }

        return $values;
    }

    public function check(mixed $value, mixed $config): ?string
    {
        return is_array($config) && ! in_array($value, $config, true) ? 'not_allowed' : null;
    }
}
