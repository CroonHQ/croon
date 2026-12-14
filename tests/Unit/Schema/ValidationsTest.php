<?php

declare(strict_types=1);

use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Validations\Pattern;
use Croon\Schema\Validations\Validations;
use Croon\Validation\ValidationFailed;

/**
 * @return array<string, mixed>|array<string, string>
 */
function normalizedValidations(string $type, mixed $input): array
{
    $fieldType = FieldTypes::core()->find($type) ?? throw new LogicException("No {$type} type.");

    try {
        return Validations::core()->normalize($input, $fieldType, $fieldType->normalizeSettings([]));
    } catch (ValidationFailed $exception) {
        return ['errors' => $exception->errors];
    }
}

it('normalizes validations into canonical order and drops those turned off', function (string $type, mixed $input, array $expected): void {
    expect(normalizedValidations($type, $input))->toBe($expected);
})->with([
    ['text', [], []],
    ['text', ['values' => ['a', 'b'], 'unique' => true, 'length' => ['max' => 10, 'min' => 2]], ['unique' => true, 'length' => ['min' => 2, 'max' => 10], 'values' => ['a', 'b']]],
    ['text', ['unique' => false], []],
    ['text', ['pattern' => ['regex' => '^[a-z-]+$']], ['pattern' => ['regex' => '^[a-z-]+$', 'description' => '']]],
    ['text', ['pattern' => ['regex' => 'a/b', 'description' => ' Slashes work ']], ['pattern' => ['regex' => 'a/b', 'description' => 'Slashes work']]],
    ['longText', ['length' => ['min' => 0]], ['length' => ['min' => 0]]],
    ['number', ['range' => ['min' => -1.5, 'max' => 10]], ['range' => ['min' => -1.5, 'max' => 10]]],
    ['email', ['unique' => true], ['unique' => true]],
    ['boolean', ['accepted' => []], ['accepted' => ['description' => '']]],
    ['boolean', ['accepted' => ['description' => ' Accept the terms. ']], ['accepted' => ['description' => 'Accept the terms.']]],
]);

it('refuses validations that are unknown, unsupported, or badly configured', function (string $type, mixed $input, array $errors): void {
    expect(normalizedValidations($type, $input))->toBe(['errors' => $errors]);
})->with([
    ['text', ['required' => true], ['validations.required' => 'unknown']],
    ['boolean', ['unique' => true], ['validations.unique' => 'unsupported']],
    ['longText', ['pattern' => ['regex' => 'a']], ['validations.pattern' => 'unsupported']],
    ['text', ['a', 'b'], ['validations' => 'invalid']],
    ['text', ['unique' => 'yes'], ['validations.unique' => 'invalid']],
    ['text', ['length' => []], ['validations.length' => 'required']],
    ['text', ['length' => ['min' => 5, 'max' => 2]], ['validations.length.max' => 'invalid']],
    ['text', ['length' => ['min' => -1, 'max' => 1_000_001]], ['validations.length.min' => 'invalid', 'validations.length.max' => 'invalid']],
    ['text', ['length' => ['max' => 1.5]], ['validations.length.max' => 'invalid']],
    ['text', ['length' => ['maximum' => 3]], ['validations.length.maximum' => 'unknown']],
    ['number', ['range' => ['min' => '1']], ['validations.range.min' => 'invalid']],
    ['text', ['pattern' => ['regex' => '']], ['validations.pattern.regex' => 'required']],
    ['text', ['pattern' => ['regex' => '([a-z']], ['validations.pattern.regex' => 'invalid']],
    ['text', ['pattern' => ['regex' => str_repeat('a', 501)]], ['validations.pattern.regex' => 'too_long']],
    ['text', ['pattern' => ['regex' => 'a', 'description' => str_repeat('a', 201)]], ['validations.pattern.description' => 'too_long']],
    ['text', ['values' => []], ['validations.values' => 'invalid']],
    ['text', ['values' => ['a', 'a']], ['validations.values' => 'invalid']],
    ['text', ['values' => ['a', '']], ['validations.values' => 'invalid']],
    ['text', ['values' => ["two\nlines"]], ['validations.values' => 'invalid']],
    ['text', ['accepted' => []], ['validations.accepted' => 'unsupported']],
    ['boolean', ['accepted' => true], ['validations.accepted' => 'invalid']],
    ['boolean', ['accepted' => ['description' => str_repeat('a', 201)]], ['validations.accepted.description' => 'too_long']],
    ['boolean', ['accepted' => ['message' => 'Hi']], ['validations.accepted.message' => 'unknown']],
]);

it('checks values against each validation', function (mixed $value, array $validations, ?string $error): void {
    $byName = array_filter($validations, is_string(...), ARRAY_FILTER_USE_KEY);

    expect(Validations::core()->check($value, $byName))->toBe($error);
})->with([
    ['abc', ['length' => ['min' => 3, 'max' => 3]], null],
    ['ab', ['length' => ['min' => 3]], 'too_short'],
    ['abcd', ['length' => ['max' => 3]], 'too_long'],
    ['àéî', ['length' => ['max' => 3]], null],
    [5, ['range' => ['min' => 5, 'max' => 5]], null],
    [4.9, ['range' => ['min' => 5]], 'too_small'],
    [11, ['range' => ['max' => 10]], 'too_large'],
    ['my-slug', ['pattern' => ['regex' => '^[a-z-]+$', 'description' => '']], null],
    ['My slug', ['pattern' => ['regex' => '^[a-z-]+$', 'description' => '']], 'pattern'],
    ['à', ['pattern' => ['regex' => '^\p{L}$', 'description' => '']], null],
    ['a/b', ['pattern' => ['regex' => '^a/b$', 'description' => '']], null],
    ["my-slug\n", ['pattern' => ['regex' => '^[a-z0-9-]+$', 'description' => '']], 'pattern'],
    [str_repeat('a', 5000) . '!', ['pattern' => ['regex' => '(a+)+$', 'description' => '']], 'pattern'],
    ['b', ['values' => ['a', 'b']], null],
    ['c', ['values' => ['a', 'b']], 'not_allowed'],
    ['taken', ['unique' => true], null],
    [true, ['accepted' => ['description' => '']], null],
    [false, ['accepted' => ['description' => '']], 'accepted'],
]);

it('escapes unescaped slashes between the delimiters', function (string $regex, string $delimited): void {
    expect(Pattern::delimited($regex))->toBe($delimited);
})->with([
    ['^a/b$', '/^a\/b$/uD'],
    ['^a\/b$', '/^a\/b$/uD'],
    ['^a\\\\/b$', '/^a\\\\\/b$/uD'],
    ['[/]', '/[\/]/uD'],
]);
