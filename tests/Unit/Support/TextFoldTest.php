<?php

declare(strict_types=1);

use Croon\Support\TextFold;

it('drops case and accents, with and without the intl extension', function (string $text, string $folded): void {
    expect((new TextFold(normalizer: true))->fold($text))->toBe($folded)
        ->and((new TextFold(normalizer: false))->fold($text))->toBe($folded);
})->with([
    'accented capital' => ['École', 'ecole'],
    'all capitals' => ['NOTÍCIA', 'noticia'],
    'spelled-out letters' => ['Straße Øre', 'strasse ore'],
    'punctuation kept' => ['50% off_now!', '50% off_now!'],
]);
