<?php

declare(strict_types=1);

namespace Croon\Schema\Validations;

use Croon\Schema\FieldTypes\FieldType;
use Croon\Validation\ValidationFailed;

/**
 * No two records of a model may hold the same value in this field (per
 * language, for translated fields). Written as `true`; `false` turns it off.
 * The content layer compares records when saving, so `check` accepts all.
 */
final readonly class Unique implements Validation
{
    public function name(): string
    {
        return 'unique';
    }

    public function normalize(mixed $config, FieldType $type, array $settings): ?bool
    {
        if (! is_bool($config)) {
            throw new ValidationFailed(['unique' => 'invalid']);
        }

        return $config ? true : null;
    }

    public function check(mixed $value, mixed $config): ?string
    {
        return null;
    }
}
