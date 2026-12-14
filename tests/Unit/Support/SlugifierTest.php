<?php

declare(strict_types=1);

use Croon\Support\Slugifier;

/**
 * The cases the panel's slugify is tested with, so both make the same slugs.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function slugCases(): array
{
    $cases = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/panel/src/panel/editors/slugCases.json'), true, flags: JSON_THROW_ON_ERROR);
    $named = [];

    foreach (is_array($cases) ? $cases : [] as $case) {
        if (is_array($case) && is_string($case[0] ?? null) && is_string($case[1] ?? null)) {
            $named[$case[0] === '' ? '(empty)' : $case[0]] = [$case[0], $case[1]];
        }
    }

    return $named;
}

it('makes the same slugs as the panel, with and without the intl extension', function (string $text, string $slug): void {
    expect((new Slugifier(normalizer: true))->slug($text))->toBe($slug)
        ->and((new Slugifier(normalizer: false))->slug($text))->toBe($slug);
})->with(slugCases());

it('stops at the longest slug without ending in a hyphen', function (): void {
    $slug = (new Slugifier())->slug(str_repeat('word ', 80));

    expect(strlen($slug))->toBeLessThanOrEqual(255)
        ->and($slug)->not->toEndWith('-');
});
