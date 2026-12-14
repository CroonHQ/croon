<?php

declare(strict_types=1);

use Croon\Content\Samples\NamedSamples;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Presentation;
use Croon\Schema\Validations\Validations;
use Croon\Tests\Support\FakeSampleSource;

/**
 * A field of a core type called `$apiKey`, with its settings and
 * validations normalized.
 *
 * @param  array<mixed>  $settings
 * @param  array<mixed>  $validations
 */
function namedField(string $apiKey, string $type, array $settings = [], array $validations = []): Field
{
    $fieldType = FieldTypes::core()->find($type) ?? throw new LogicException("No {$type} type.");
    $settings = $fieldType->normalizeSettings($settings);

    return new Field('f_named0000000', $apiKey, $type, 'Named', false, false, null, $settings, Validations::core()->normalize($validations, $fieldType, $settings), new Presentation('', '', 'input'));
}

/**
 * The values a field gets over a few seeds.
 *
 * @return list<mixed>
 */
function namedValues(Field $field): array
{
    return array_map(static fn(int $seed): mixed => (new NamedSamples())->value($field, new FakeSampleSource($seed)), range(1, 20));
}

it('makes text that fits what a field is called', function (string $apiKey, string $pattern): void {
    foreach (namedValues(namedField($apiKey, 'text')) as $value) {
        expect($value)->toBeString()->toMatch($pattern);
    }
})->with([
    'email' => ['email', '/^[a-z]+\.[a-z]+@example\.com$/'],
    'email at the end of a camel-case name' => ['contactEmail', '/@example\.com$/'],
    'phone' => ['phone', '/^\+1 \d{3} 555 01\d{2}$/'],
    'phone number' => ['phone_number', '/^\+1 \d{3} 555 01\d{2}$/'],
    'city' => ['city', '/^\p{Lu}\p{Ll}+$/u'],
    'street address' => ['streetAddress', '/^\p{Lu}.* \d+$/u'],
    'postal code' => ['billing_postal_code', '/^\d{5}$/'],
    'first name' => ['firstName', '/^[A-Z][a-z]+$/'],
    'author' => ['author', '/^[A-Z][a-z]+ [A-Z][a-z]+$/'],
    'website' => ['website', '/^https:\/\/[a-z-]+\.example\.com$/'],
]);

it('makes numbers that fit what a field is called', function (string $apiKey, bool $integer, int|float $min, int|float $max): void {
    foreach (namedValues(namedField($apiKey, 'number', ['integer' => $integer])) as $value) {
        expect($value)->toBeGreaterThanOrEqual($min)->toBeLessThanOrEqual($max);

        if ($integer) {
            expect($value)->toBeInt();
        }
    }
})->with([
    'price' => ['price', false, 4, 500],
    'whole price' => ['price', true, 5, 500],
    'year' => ['publicationYear', true, 1996, 2026],
    'age' => ['age', true, 18, 80],
    'rating' => ['rating', true, 1, 5],
    'quantity' => ['stock', true, 0, 100],
    'percent' => ['discount_percent', true, 0, 100],
]);

it('gives prices cents shops use', function (): void {
    foreach (namedValues(namedField('price', 'number')) as $value) {
        expect([0.0, 0.5, 0.95, 0.99])->toContain(is_int($value) || is_float($value) ? round(fmod($value, 1), 2) : null);
    }
});

it('leaves a field to its type when its name says nothing it can hold', function (string $apiKey, string $type, array $validations): void {
    expect(array_filter(namedValues(namedField($apiKey, $type, [], $validations)), static fn(mixed $value): bool => $value !== null))->toBe([]);
})->with([
    'a name that may be anything' => ['name', 'text', []],
    'a word that is not the last' => ['emailSubject', 'text', []],
    'a number named as a text' => ['city', 'number', []],
    'a text named as a number' => ['price', 'text', []],
    'another type' => ['email', 'email', []],
    'a unique field' => ['email', 'text', ['unique' => true]],
]);
