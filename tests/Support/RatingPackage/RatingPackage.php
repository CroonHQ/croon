<?php

declare(strict_types=1);

namespace Croon\Tests\Support\RatingPackage;

use Croon\Extension\Extension;
use Croon\Extension\Registry;
use Croon\Schema\FieldTypes\NumberType;
use Croon\Schema\FieldTypes\TextType;

/**
 * A package as Pro or an extension would be, adding two field types: a
 * number shown as stars, `acme.rating`, which may be `acme.even` and is
 * typed for sites as `AcmeStars`, and a line of text, `acme.tagline`.
 */
final readonly class RatingPackage implements Extension
{
    public static function rating(): PackageType
    {
        return new PackageType('acme.rating', new NumberType(), ['acme.even'], ['acme.stars'], 'AcmeStars', "/** A rating, in stars. */\nexport type AcmeStars = 1 | 2 | 3 | 4 | 5");
    }

    public function register(Registry $registry): void
    {
        $registry->addValidation(new EvenValidation());
        $registry->addFieldType(self::rating());
        $registry->addFieldType(new PackageType('acme.tagline', new TextType(), [], ['input']));
    }
}
