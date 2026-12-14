<?php

declare(strict_types=1);

use Croon\Media\ImageLimits;
use Croon\Media\UploadLimits;

it('reads sizes as PHP writes them', function (string $value, int $bytes): void {
    expect(ImageLimits::bytes($value))->toBe($bytes);
})->with([['128M', 134_217_728], ['1G', 1_073_741_824], ['512k', 524_288], ['1000', 1000], ['-1', -1]]);

it('allows a pixel for every 10 bytes of memory, up to 50 megapixels', function (): void {
    $limits = new ImageLimits(12_000_000);

    expect($limits->allows(4000, 3000))->toBeTrue()
        ->and($limits->allows(4001, 3000))->toBeFalse()
        ->and((new ImageLimits())->maxPixels)->toBeLessThanOrEqual(ImageLimits::MAX_PIXELS);
});

it('raises a low memory limit so large photos can be processed', function (): void {
    $before = (string) ini_get('memory_limit');
    ini_set('memory_limit', '256M');

    try {
        expect((new ImageLimits())->allows(7456, 4967))->toBeTrue()
            ->and(ini_get('memory_limit'))->toBe('512M');
    } finally {
        ini_set('memory_limit', $before);
    }
});

it('sends chunks that fit PHP\'s limits on one request', function (?string $file, ?string $post, int $chunk, int $request): void {
    $limits = new UploadLimits($file, $post);

    expect([$limits->chunkBytes, $limits->requestBytes])->toBe([$chunk, $request]);
})->with([
    'generous' => ['64M', '64M', 2_097_152, 67_043_328],
    'small files' => ['1M', '8M', 1_048_576, 1_048_576],
    'small posts' => ['2M', '1M', 983_040, 983_040],
    'no limit' => ['0', '0', 2_097_152, 0],
]);
