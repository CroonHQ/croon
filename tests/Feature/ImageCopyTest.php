<?php

declare(strict_types=1);

use Croon\Extension\ImageCopy;
use Croon\Paths;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * An installed installation and its admin's session, to make copies of its
 * images as packages do (`ExtensionServices::imageCopy()`), such as Pro
 * asking an AI provider for an image's alt text.
 *
 * @return array{Paths, string}
 */
function copyingInstallation(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    return [$paths, signIn($paths)];
}

it('reduces an image to fit the longest side, re-encoded without its metadata', function (): void {
    [$paths, $session] = copyingInstallation();
    $original = MediaFiles::jpegWithMetadata(1, 1600, 1200);
    $id = MediaFiles::asset($paths, $session, 'photo.jpg', $original);

    $copy = testContainer($paths)->extensionServices()->imageCopy($id, 1024);
    $size = $copy === null ? false : getimagesizefromstring($copy->bytes);

    expect($copy)->toBeInstanceOf(ImageCopy::class)
        ->and($copy?->width)->toBe(1024)
        ->and($copy?->height)->toBe(768)
        ->and($copy?->mime)->toBeIn(['image/webp', 'image/jpeg'])
        ->and($size === false ? null : [$size[0], $size[1], $size['mime']])->toBe([1024, 768, $copy?->mime])
        ->and($copy?->bytes)->not->toBe($original)
        ->and($copy?->bytes)->not->toContain('Exif')
        ->and(glob($paths->storage('image-copy-*')))->toBe([]);
});

it('turns a portrait image the right way up and never enlarges a small one', function (): void {
    [$paths, $session] = copyingInstallation();
    $turned = MediaFiles::asset($paths, $session, 'turned.jpg', MediaFiles::jpegWithMetadata(6, 1200, 300));
    $small = MediaFiles::asset($paths, $session, 'small.png', MediaFiles::png(120, 80));
    $services = testContainer($paths)->extensionServices();

    expect([$services->imageCopy($turned, 600)?->width, $services->imageCopy($turned, 600)?->height])->toBe([150, 600])
        ->and([$services->imageCopy($small, 1024)?->width, $services->imageCopy($small, 1024)?->height])->toBe([120, 80]);
});

it('has no copy of what is not an image it can process, nor of an asset that does not exist', function (): void {
    [$paths, $session] = copyingInstallation();
    $svg = MediaFiles::asset($paths, $session, 'logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>');
    $pdf = MediaFiles::asset($paths, $session, 'doc.pdf', "%PDF-1.4\n%%EOF\n");
    $services = testContainer($paths)->extensionServices();

    expect($services->imageCopy($svg, 1024))->toBeNull()
        ->and($services->imageCopy($pdf, 1024))->toBeNull()
        ->and($services->imageCopy('01a1dc34-e3fb-70cd-b937-b5b9d5455d02', 1024))->toBeNull();
});

it('has no copy of an image whose file the server cannot decode', function (): void {
    [$paths, $session] = copyingInstallation();
    $id = MediaFiles::asset($paths, $session, 'photo.png', MediaFiles::png(400, 300));
    $file = $paths->media("{$id}/r1/photo.png");
    // Changed on disk since: a sound header over pixels that do not decode.
    file_put_contents($file, MediaFiles::pngClaiming(400, 300));

    // libpng also reports the broken data as a warning, which PHPUnit counts despite GdProcessor's `@`.
    set_error_handler(static fn(): bool => true, E_WARNING);

    try {
        $copy = testContainer($paths)->extensionServices()->imageCopy($id, 1024);
    } finally {
        restore_error_handler();
    }

    expect(is_file($file))->toBeTrue()
        ->and($copy)->toBeNull()
        ->and(glob($paths->storage('image-copy-*')))->toBe([]);
});
