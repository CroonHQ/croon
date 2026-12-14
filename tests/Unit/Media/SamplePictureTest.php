<?php

declare(strict_types=1);

use Croon\Media\SamplePicture;

it('draws a PNG of the shape asked for, its longer side 1600 pixels', function (int $across, int $down, int $width, int $height): void {
    $picture = SamplePicture::ofRatio($across, $down, 0);
    $size = getimagesizefromstring($picture->png());

    expect([$picture->width, $picture->height])->toBe([$width, $height])
        ->and($size === false ? null : [$size[0], $size[1], $size['mime']])->toBe([$width, $height, 'image/png']);
})->with([
    'landscape' => [3, 2, 1600, 1067],
    'wide' => [16, 9, 1600, 900],
    'square' => [1, 1, 1600, 1600],
    'portrait' => [2, 3, 1067, 1600],
]);

it('draws each variant in its own colours, and the same picture every time', function (): void {
    $first = SamplePicture::ofRatio(3, 2, 0)->png();

    expect(SamplePicture::ofRatio(3, 2, 1)->png())->not->toBe($first)
        ->and(SamplePicture::ofRatio(3, 2, 0)->png())->toBe($first)
        ->and(SamplePicture::ofRatio(3, 2, 3)->png())->toBe($first);
});

it('draws hills and a sun over the background', function (): void {
    $image = imagecreatefromstring(SamplePicture::ofRatio(3, 2, 0)->png());
    $colour = static fn(int $x, int $y): int|false => $image === false ? false : imagecolorat($image, $x, $y);

    expect($image)->not->toBeFalse()
        ->and($colour(10, 10))->toBe(0)
        ->and($colour((int) (0.76 * 1600), (int) (0.28 * 1067)))->toBe(1)
        ->and($colour(10, 1060))->toBe(2)
        ->and($colour((int) (0.66 * 1600), 1060))->toBe(3);
});
