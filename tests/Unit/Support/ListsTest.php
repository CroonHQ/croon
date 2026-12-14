<?php

declare(strict_types=1);

use Croon\Support\Lists;

it('returns lists of distinct strings as they are', function (): void {
    expect(Lists::uniqueStrings(['b', 'a']))->toBe(['b', 'a'])
        ->and(Lists::uniqueStrings([]))->toBe([]);
});

it('refuses anything else', function (mixed $value): void {
    expect(Lists::uniqueStrings($value))->toBeNull();
})->with([
    'not an array' => ['a'],
    'a map' => [['x' => 'a']],
    'a non-string item' => [['a', 1]],
    'a duplicate' => [['a', 'a']],
    'null' => [null],
]);
