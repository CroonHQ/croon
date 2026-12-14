<?php

declare(strict_types=1);

namespace Croon\Tests\Support\RatingPackage;

use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\Validations\Validation;

/**
 * The validation of a package, `acme.even`: whole numbers that are even.
 */
final readonly class EvenValidation implements Validation
{
    public function name(): string
    {
        return 'acme.even';
    }

    public function normalize(mixed $config, FieldType $type, array $settings): mixed
    {
        return $config === true ? true : null;
    }

    public function check(mixed $value, mixed $config): ?string
    {
        return is_int($value) && $value % 2 !== 0 ? 'odd' : null;
    }
}
