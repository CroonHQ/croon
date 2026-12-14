<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Media\Asset;
use Croon\Media\DerivedImages;
use Croon\Media\GdProcessor;
use Croon\Media\ImageLimits;
use Croon\Media\Variant;
use Croon\Media\WorkingCopy;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

it('leaves images too large for the server\'s memory as uploaded', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $id = MediaFiles::asset($paths, signIn($paths), 'large.jpg', MediaFiles::jpeg(400, 300));
    $container = new Container($paths);
    $asset = $container->assets()->find($id) ?? throw new LogicException('No asset.');
    $tight = new DerivedImages(new GdProcessor(), new ImageLimits(100_000), $container->mediaFiles());
    $roomy = new DerivedImages(new GdProcessor(), new ImageLimits(200_000), $container->mediaFiles());

    expect($tight->derivable($asset))->toBeFalse()
        ->and($tight->path($asset, new Variant(160), 'webp'))->toBeNull()
        ->and($roomy->derivable($asset))->toBeTrue()
        ->and($roomy->formats($asset))->toBe(['webp', 'jpg'])
        ->and($roomy->path($asset, new Variant(160), 'webp'))->toBe($paths->media("{$id}/r1/w160/large.webp"));
});

it('takes a working copy only for images it cannot process, and only one it can', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $id = MediaFiles::asset($paths, signIn($paths), 'large.jpg', MediaFiles::jpeg(400, 300));
    $container = new Container($paths);
    $asset = $container->assets()->find($id) ?? throw new LogicException('No asset.');
    $tight = new DerivedImages(new GdProcessor(), new ImageLimits(100_000), $container->mediaFiles());
    $roomy = new DerivedImages(new GdProcessor(), new ImageLimits(200_000), $container->mediaFiles());
    $withCopy = static fn(int $width, int $height): Asset => new Asset($asset->id, $asset->kind, $asset->mime, $asset->size, $asset->name, $asset->file, $asset->width, $asset->height, $asset->orientation, $asset->hash, null, [], [], 1, $asset->createdBy, $asset->updatedBy, $asset->createdAt, $asset->updatedAt, null, new WorkingCopy($width, $height, 'image/png'));

    expect($tight->acceptsCopy('image/jpeg', 400, 300))->toBeTrue()
        ->and($roomy->acceptsCopy('image/jpeg', 400, 300))->toBeFalse()
        ->and($tight->acceptsCopy('image/svg+xml', 400, 300))->toBeFalse()
        ->and((new DerivedImages(null, new ImageLimits(100_000), $container->mediaFiles()))->acceptsCopy('image/jpeg', 400, 300))->toBeFalse()
        ->and($tight->derivable($withCopy(200, 150)))->toBeTrue()
        ->and($tight->formats($withCopy(200, 150)))->toBe(['webp', 'png'])
        ->and($tight->widths($withCopy(200, 150)))->toBe([160])
        ->and($tight->derivable($withCopy(390, 293)))->toBeFalse();
});

it('tries again an hour after the making of a size killed the request', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $id = MediaFiles::asset($paths, signIn($paths), 'large.jpg', MediaFiles::jpeg(400, 300));
    $directory = $paths->media("{$id}/r1/w160");
    mkdir($directory, recursive: true);
    touch("{$directory}/large.webp.lock", time() - 3601);

    $response = request('GET', "/media/{$id}/r1/w160/large.webp", $paths->root);

    expect($response->getStatusCode())->toBe(200)
        ->and(is_file("{$directory}/large.webp"))->toBeTrue()
        ->and(is_file("{$directory}/large.webp.lock"))->toBeFalse();
});

it('does not try again at once a size whose making killed the request', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $id = MediaFiles::asset($paths, signIn($paths), 'large.jpg', MediaFiles::jpeg(400, 300));
    $directory = $paths->media("{$id}/r1/w160");
    mkdir($directory, recursive: true);
    touch("{$directory}/large.webp.lock");

    $response = request('GET', "/media/{$id}/r1/w160/large.webp", $paths->root);

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe("/media/{$id}/r1/large.jpg")
        ->and(is_file("{$directory}/large.webp"))->toBeFalse();
});

it('redirects derived sizes of images it cannot process to the original', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $id = MediaFiles::asset($paths, signIn($paths), 'large.jpg', MediaFiles::jpeg(400, 300));
    (new Container($paths))->connection()->execute('UPDATE ' . (new Container($paths))->connection()->table('assets') . ' SET width = 20000, height = 20000');
    $response = request('GET', "/media/{$id}/r1/w160/large.webp", $paths->root);

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe("/media/{$id}/r1/large.jpg");
});
