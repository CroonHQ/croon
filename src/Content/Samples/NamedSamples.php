<?php

declare(strict_types=1);

namespace Croon\Content\Samples;

use Croon\Schema\Field;
use Croon\Schema\FieldTypes\SampleSource;

/**
 * Sample values that fit what a field is called: an `email` text gets an
 * address, a `phone` a phone number, a `price` number a price, a `city` a
 * city. Placeholder Latin in a phone field, or 734.18 as a year, hides
 * how a site will look with real content, which these show. The name is
 * read from the field's API name by its last word, or its last two
 * (`contactEmail`, `postal_code`), so a field named only `name`, which
 * may be a person's or a category's, keeps its type's sample.
 *
 * Names, streets, and companies are made up; phone numbers are in the
 * range kept for fiction (`555 01xx`) and addresses at `example.com`, so
 * none reaches anyone. A value only fits a text or a number field, as
 * the kind asks, and `SampleValues` still checks it against the field's
 * validations, falling back to the type's own sample when it does not
 * fit. A unique field, or one a unique slug is made from, always gets
 * its type's sample, which repeats less.
 */
final readonly class NamedSamples
{
    /** Kinds of text by the word or two words a field's API name ends with. */
    private const array TEXT = [
        'email' => 'email', 'mail' => 'email', 'emailaddress' => 'email',
        'phone' => 'phone', 'telephone' => 'phone', 'tel' => 'phone', 'mobile' => 'phone', 'fax' => 'phone',
        'phonenumber' => 'phone', 'mobilenumber' => 'phone', 'telephonenumber' => 'phone',
        'city' => 'city', 'town' => 'city',
        'country' => 'country',
        'street' => 'street', 'streetaddress' => 'street',
        'zip' => 'postcode', 'zipcode' => 'postcode', 'postcode' => 'postcode', 'postalcode' => 'postcode',
        'firstname' => 'firstName', 'givenname' => 'firstName',
        'lastname' => 'lastName', 'surname' => 'lastName', 'familyname' => 'lastName',
        'fullname' => 'fullName', 'author' => 'fullName', 'authorname' => 'fullName', 'contactname' => 'fullName', 'personname' => 'fullName',
        'company' => 'company', 'companyname' => 'company', 'organization' => 'company', 'organisation' => 'company', 'employer' => 'company',
        'website' => 'website',
    ];

    /** Kinds of number by the word or two words a field's API name ends with. */
    private const array NUMBER = [
        'price' => 'price', 'cost' => 'price', 'fee' => 'price',
        'year' => 'year',
        'age' => 'age',
        'rating' => 'rating', 'stars' => 'rating',
        'quantity' => 'quantity', 'qty' => 'quantity', 'stock' => 'quantity',
        'percent' => 'percent', 'percentage' => 'percent',
    ];

    private const array FIRST_NAMES = ['Anna', 'Marc', 'Laura', 'David', 'Sofia', 'Paul', 'Elena', 'Jordi', 'Clara', 'Lucas', 'Marta', 'Hugo'];

    private const array LAST_NAMES = ['Puig', 'Garcia', 'Martin', 'Rossi', 'Silva', 'Moreau', 'Novak', 'Jensen', 'Costa', 'Ferrer'];

    private const array CITIES = ['Barcelona', 'Girona', 'Lisboa', 'Lyon', 'Bologna', 'Porto', 'Valencia', 'Rotterdam', 'Dublin', 'Graz', 'Gent', 'Kraków'];

    private const array COUNTRIES = ['Andorra', 'Spain', 'France', 'Italy', 'Portugal', 'Germany', 'Ireland', 'Netherlands', 'Belgium', 'Austria'];

    private const array STREETS = ['Carrer Major', 'Via Roma', 'Rua Augusta', 'Rue Lepic', 'Calle Mayor', 'Gran Via', 'Passeig del Mar'];

    private const array COMPANIES = ['Northwind', 'Blue Harbour', 'Olivera Studio', 'Tramuntana Labs', 'Brightfield', 'Casa Vella', 'Fieldnote'];

    /**
     * A value for `$field` that fits its API name, or null when the name
     * says nothing the field's type can hold.
     */
    public function value(Field $field, SampleSource $source): mixed
    {
        if ($field->hasValidation('unique')) {
            return null;
        }

        $kinds = match ($field->type) {
            'text' => self::TEXT,
            'number' => self::NUMBER,
            default => [],
        };
        $kind = null;

        foreach (self::endings($field->apiKey) as $ending) {
            $kind ??= $kinds[$ending] ?? null;
        }

        return match ($kind) {
            null => null,
            'email' => strtolower($source->pick(self::FIRST_NAMES) . '.' . $source->pick(self::LAST_NAMES)) . '@example.com',
            'phone' => sprintf('+1 %d 555 01%02d', $source->pick([212, 305, 415, 617, 702]), $source->integer(0, 99)),
            'city' => $source->pick(self::CITIES),
            'country' => $source->pick(self::COUNTRIES),
            'street' => $source->pick(self::STREETS) . ' ' . $source->integer(1, 120),
            'postcode' => (string) $source->integer(10_000, 99_999),
            'firstName' => $source->pick(self::FIRST_NAMES),
            'lastName' => $source->pick(self::LAST_NAMES),
            'fullName' => $source->pick(self::FIRST_NAMES) . ' ' . $source->pick(self::LAST_NAMES),
            'company' => $source->pick(self::COMPANIES),
            'website' => 'https://' . strtolower(str_replace(' ', '-', $source->pick(self::COMPANIES))) . '.example.com',
            default => $this->number($kind, $field->settings['integer'] === true, $source),
        };
    }

    private function number(string $kind, bool $integer, SampleSource $source): int|float
    {
        return match ($kind) {
            'price' => $integer ? $source->integer(5, 500) : $source->integer(4, 499) + $source->pick([0, 0.5, 0.95, 0.99]),
            'year' => (int) $source->now()->format('Y') - $source->integer(0, 30),
            'age' => $source->integer(18, 80),
            'rating' => $source->integer(1, 5),
            'quantity' => $source->integer(0, 100),
            default => $source->integer(0, 20) * 5,
        };
    }

    /**
     * The last word of an API name and its last two together, lowercase:
     * `billingPostalCode` and `billing_postal_code` end with `code` and
     * `postalcode`.
     *
     * @return list<string>
     */
    private static function endings(string $apiKey): array
    {
        $words = preg_split('/[_\-]+|(?<=[a-z0-9])(?=[A-Z])/', $apiKey, -1, PREG_SPLIT_NO_EMPTY);
        $words = array_map(strtolower(...), $words === false ? [] : $words);
        $last = array_pop($words);

        if ($last === null) {
            return [];
        }

        $before = array_pop($words);

        return $before === null ? [$last] : [$before . $last, $last];
    }
}
