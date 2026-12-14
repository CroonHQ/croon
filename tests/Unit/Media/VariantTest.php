<?php

declare(strict_types=1);

use Croon\Media\FocalPoint;
use Croon\Media\Frame;
use Croon\Media\Variant;

it('reads only the allowed widths and aspects', function (string $segment, ?string $parsed): void {
    expect(Variant::parse($segment)?->segment())->toBe($parsed);
})->with([
    ['w640', 'w640'],
    ['w2560-16x9', 'w2560-16x9'],
    ['w641', null],
    ['w100', null],
    ['w640-16x10', null],
    ['w640-', null],
    ['640', null],
    ['w0640', null],
]);

it('scales to the width and never enlarges', function (): void {
    expect((new Variant(320))->frame(800, 600, FocalPoint::center()))->toEqual(new Frame(0, 0, 800, 600, 320, 240))
        ->and((new Variant(960))->frame(800, 600, FocalPoint::center()))->toBeNull();
});

it('crops to the aspect around the focal point, kept inside the image', function (FocalPoint $focus, array $origin): void {
    $frame = (new Variant(160, [1, 1]))->frame(800, 400, $focus);

    expect([$frame?->x, $frame?->y, $frame?->width, $frame?->height, $frame?->targetWidth, $frame?->targetHeight])
        ->toBe([...$origin, 400, 400, 160, 160]);
})->with([
    'centre' => [FocalPoint::center(), [200, 0]],
    'left' => [new FocalPoint(0.1, 0.5), [0, 0]],
    'right' => [new FocalPoint(0.9, 0.5), [400, 0]],
    'a quarter in' => [new FocalPoint(0.4, 0.5), [120, 0]],
]);

it('refuses a crop narrower than the width asked for', function (): void {
    // A 9:16 crop of a 400 × 300 image is 168 wide.
    expect((new Variant(320, [9, 16]))->frame(400, 300, FocalPoint::center()))->toBeNull()
        ->and((new Variant(160, [9, 16]))->frame(400, 300, FocalPoint::center()))->toEqual(new Frame(116, 1, 168, 298, 160, 284));
});

it('reads focal points from 0 to 1 only', function (mixed $value, ?array $expected): void {
    expect(FocalPoint::from($value)?->toArray())->toBe($expected);
})->with([
    [['x' => 0, 'y' => 1], ['x' => 0.0, 'y' => 1.0]],
    [['x' => 0.33333, 'y' => 0.5], ['x' => 0.3333, 'y' => 0.5]],
    [['x' => 1.5, 'y' => 0], null],
    [['y' => 0, 'x' => 0], null],
    [['x' => '0.5', 'y' => 0.5], null],
    ['centre', null],
]);
