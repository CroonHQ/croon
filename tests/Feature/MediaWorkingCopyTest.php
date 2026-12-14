<?php

declare(strict_types=1);

use Croon\Backups\BackupSources;
use Croon\Container;
use Croon\Media\Asset;
use Croon\Paths;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * An installation with an admin, signed in; returns its paths and session.
 *
 * @return array{0: Paths, 1: string}
 */
function copyInstallation(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    return [$paths, signIn($paths)];
}

/**
 * Adds a 60-megapixel image, more than the server ever processes, with a
 * working copy; returns the asset's ID.
 */
function assetWithCopy(Paths $paths, string $session, string $copy): string
{
    $response = MediaFiles::create($paths, $session, 'huge.png', MediaFiles::pngClaiming(10_000, 6000), [
        'copy' => MediaFiles::upload($paths, $session, 'copy.jpg', $copy),
    ]);

    return jsonText($response, 'asset.id');
}

function storedAsset(Paths $paths, string $id): Asset
{
    return (new Container($paths))->assets()->find($id) ?? throw new LogicException('No asset.');
}

it('keeps the original and makes every derived size from the working copy', function (): void {
    [$paths, $session] = copyInstallation();
    $original = MediaFiles::pngClaiming(10_000, 6000);
    $response = MediaFiles::create($paths, $session, 'huge.png', $original, [
        'copy' => MediaFiles::upload($paths, $session, 'copy.jpg', MediaFiles::jpeg(1280, 768)),
    ]);
    $id = jsonText($response, 'asset.id');
    $asset = storedAsset($paths, $id);
    $site = (new Container($paths))->assetPresenter('https://example.com')->forSite($asset, 'en', 'en');
    $srcset = is_array($site['srcset']) ? $site['srcset'] : [];
    $derived = request('GET', "/media/{$id}/r1/w640/huge.webp", $paths->root);
    $size = getimagesize($paths->media("{$id}/r1/w640/huge.webp"));

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'asset.url'))->toBe("media/{$id}/r1/huge.png")
        ->and(json($response, 'asset.width'))->toBe(10_000)
        ->and(json($response, 'asset.height'))->toBe(6000)
        ->and(json($response, 'asset.formats'))->toBe(['webp', 'jpg'])
        ->and(json($response, 'asset.maxDerivedWidth'))->toBe(1280)
        ->and(json($response, 'asset.thumbnail'))->toBe("media/{$id}/r1/w320/huge.webp")
        ->and(file_get_contents($paths->media("{$id}/r1/huge.png")))->toBe($original)
        ->and(is_file($paths->media("{$id}/r1/copy/huge.jpg")))->toBeTrue()
        ->and($derived->getStatusCode())->toBe(200)
        ->and($size === false ? null : [$size[0], $size[1]])->toBe([640, 384])
        ->and($site['url'])->toBe("https://example.com/media/{$id}/r1/huge.png")
        ->and($site['urlTemplate'])->toBe("https://example.com/media/{$id}/r1/{variant}/huge.{format}")
        ->and(array_keys($srcset))->toBe(['image/webp', 'image/jpeg'])
        ->and($srcset['image/webp'])->toContain('w1280/huge.webp 1280w')
        ->and($srcset['image/webp'])->not->toContain('1920w');
});

it('answers sizes wider than the working copy as sizes that do not exist', function (): void {
    [$paths, $session] = copyInstallation();
    $id = assetWithCopy($paths, $session, MediaFiles::jpeg(1280, 768));

    expect(request('GET', "/media/{$id}/r1/w1920/huge.webp", $paths->root)->getStatusCode())->toBe(404);
});

it('removes the uploads and the metadata of a working copy', function (): void {
    [$paths, $session] = copyInstallation();
    $copy = MediaFiles::upload($paths, $session, 'copy.jpg', MediaFiles::jpegWithMetadata(1, 1280, 768));
    $response = MediaFiles::create($paths, $session, 'huge.png', MediaFiles::pngClaiming(10_000, 6000), ['copy' => $copy]);
    $stored = (string) file_get_contents($paths->media(jsonText($response, 'asset.id') . '/r1/copy/huge.jpg'));

    expect($stored)->not->toContain('GPSLatitude')
        ->and($stored)->not->toContain('Ada Lovelace')
        ->and(MediaFiles::send($paths, $session, 'GET', "/api/admin/uploads/{$copy}")->getStatusCode())->toBe(404);
});

it('refuses a working copy that is not a smaller version of the original', function (int $width, int $height, string $bytes, string $error): void {
    [$paths, $session] = copyInstallation();
    $upload = MediaFiles::upload($paths, $session, 'huge.png', MediaFiles::pngClaiming($width, $height));
    $copy = MediaFiles::upload($paths, $session, 'copy.jpg', $bytes);
    $response = operation($paths, $session, 'assets.create', ['upload' => $upload, 'copy' => $copy]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['copy' => $error])
        ->and(json(operation($paths, $session, 'assets.list'), 'total'))->toBe(0)
        ->and(MediaFiles::send($paths, $session, 'GET', "/api/admin/uploads/{$upload}")->getStatusCode())->toBe(200);
})->with(static fn(): array => [
    'another type' => [10_000, 6000, MediaFiles::webp(1280, 768), 'unsupported_type'],
    'not an image' => [10_000, 6000, 'just some text', 'unsupported_type'],
    'a damaged image' => [10_000, 6000, substr(MediaFiles::jpeg(1280, 768), 0, 12), 'invalid_file'],
    'a picture to turn' => [10_000, 6000, MediaFiles::jpegWithMetadata(6, 1280, 768), 'invalid_file'],
    'as wide as the original' => [2000, 30_000, MediaFiles::pngClaiming(2000, 30_000), 'not_narrower'],
    'too wide' => [10_000, 6000, MediaFiles::pngClaiming(3000, 1800), 'too_wide'],
    'other proportions' => [10_000, 6000, MediaFiles::jpeg(1280, 1000), 'proportions'],
    'too large to process' => [3000, 30_000, MediaFiles::pngClaiming(2500, 25_000), 'too_large'],
]);

it('refuses a working copy whose header is sound but whose pixels cannot be decoded', function (): void {
    [$paths, $session] = copyInstallation();
    $upload = MediaFiles::upload($paths, $session, 'huge.png', MediaFiles::pngClaiming(10_000, 6000));
    $copy = MediaFiles::upload($paths, $session, 'copy.png', MediaFiles::pngClaiming(1280, 768));
    $response = operation($paths, $session, 'assets.create', ['upload' => $upload, 'copy' => $copy]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['copy' => 'invalid_file'])
        ->and(json(operation($paths, $session, 'assets.list'), 'total'))->toBe(0);
});

it('refuses a working copy that has not arrived', function (): void {
    [$paths, $session] = copyInstallation();
    $bytes = MediaFiles::jpeg(1280, 768);
    $started = MediaFiles::send($paths, $session, 'POST', '/api/admin/uploads', json: ['name' => 'copy.jpg', 'size' => strlen($bytes)]);
    $copy = jsonText($started, 'upload.id');
    MediaFiles::chunk($paths, $session, $copy, 0, substr($bytes, 0, 100));
    $upload = MediaFiles::upload($paths, $session, 'huge.png', MediaFiles::pngClaiming(10_000, 6000));

    expect(json(operation($paths, $session, 'assets.create', ['upload' => $upload, 'copy' => $copy]), 'errors'))->toBe(['copy' => 'incomplete'])
        ->and(json(operation($paths, $session, 'assets.create', ['upload' => $upload, 'copy' => str_repeat('a', 32)]), 'errors'))->toBe(['copy' => 'unknown'])
        ->and(json(operation($paths, $session, 'assets.create', ['upload' => $upload, 'copy' => 'nope']), 'errors'))->toBe(['copy' => 'invalid']);
});

it('ignores a working copy when the server can process the original', function (): void {
    [$paths, $session] = copyInstallation();
    $copy = MediaFiles::upload($paths, $session, 'copy.jpg', MediaFiles::jpeg(200, 150));
    $response = MediaFiles::create($paths, $session, 'photo.jpg', MediaFiles::jpeg(400, 300), ['copy' => $copy]);
    $id = jsonText($response, 'asset.id');

    expect($response->getStatusCode())->toBe(200)
        ->and(storedAsset($paths, $id)->copy)->toBeNull()
        ->and(json($response, 'asset.maxDerivedWidth'))->toBe(320)
        ->and(is_dir($paths->media("{$id}/r1/copy")))->toBeFalse()
        ->and(MediaFiles::send($paths, $session, 'GET', "/api/admin/uploads/{$copy}")->getStatusCode())->toBe(404);
});

it('leaves an image too large without a copy as uploaded', function (): void {
    [$paths, $session] = copyInstallation();
    $response = MediaFiles::create($paths, $session, 'huge.png', MediaFiles::pngClaiming(10_000, 6000));

    expect(json($response, 'asset.formats'))->toBe([])
        ->and(json($response, 'asset.maxDerivedWidth'))->toBeNull();
});

it('waits with the working copy while a duplicate is decided', function (): void {
    [$paths, $session] = copyInstallation();
    $original = MediaFiles::pngClaiming(10_000, 6000);
    MediaFiles::asset($paths, $session, 'huge.png', $original);
    $upload = MediaFiles::upload($paths, $session, 'huge.png', $original);
    $copy = MediaFiles::upload($paths, $session, 'copy.jpg', MediaFiles::jpeg(1280, 768));
    $duplicate = operation($paths, $session, 'assets.create', ['upload' => $upload, 'copy' => $copy]);
    $kept = operation($paths, $session, 'assets.create', ['upload' => $upload, 'copy' => $copy, 'allowDuplicate' => true]);

    expect($duplicate->getStatusCode())->toBe(409)
        ->and($kept->getStatusCode())->toBe(200)
        ->and(json($kept, 'asset.maxDerivedWidth'))->toBe(1280);
});

it('moves the working copy with the focal point', function (): void {
    [$paths, $session] = copyInstallation();
    $id = assetWithCopy($paths, $session, MediaFiles::jpeg(1280, 768));
    request('GET', "/media/{$id}/r1/w640/huge.webp", $paths->root);
    $response = operation($paths, $session, 'assets.update', ['id' => $id, 'focalPoint' => ['x' => 0.2, 'y' => 0.3]]);

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'asset.maxDerivedWidth'))->toBe(1280)
        ->and(is_file($paths->media("{$id}/r2/copy/huge.jpg")))->toBeTrue()
        ->and(is_dir($paths->media("{$id}/r1")))->toBeFalse()
        ->and(request('GET', "/media/{$id}/r2/w640-1x1/huge.webp", $paths->root)->getStatusCode())->toBe(200);
});

it('replaces the working copy with the file', function (): void {
    [$paths, $session] = copyInstallation();
    $id = assetWithCopy($paths, $session, MediaFiles::jpeg(1280, 768));
    $replaced = operation($paths, $session, 'assets.replace', [
        'id' => $id,
        'upload' => MediaFiles::upload($paths, $session, 'huge.png', MediaFiles::pngClaiming(9000, 6000)),
        'copy' => MediaFiles::upload($paths, $session, 'copy.png', MediaFiles::png(960, 640)),
    ]);

    expect($replaced->getStatusCode())->toBe(200)
        ->and(json($replaced, 'asset.formats'))->toBe(['webp', 'png'])
        ->and(json($replaced, 'asset.maxDerivedWidth'))->toBe(960)
        ->and(is_file($paths->media("{$id}/r2/copy/huge.png")))->toBeTrue()
        ->and(is_dir($paths->media("{$id}/r1")))->toBeFalse();
});

it('forgets the working copy when the file is replaced by one without', function (): void {
    [$paths, $session] = copyInstallation();
    $id = assetWithCopy($paths, $session, MediaFiles::jpeg(1280, 768));
    $replaced = operation($paths, $session, 'assets.replace', [
        'id' => $id,
        'upload' => MediaFiles::upload($paths, $session, 'photo.jpg', MediaFiles::jpeg(400, 300)),
    ]);

    expect(json($replaced, 'asset.maxDerivedWidth'))->toBe(320)
        ->and(storedAsset($paths, $id)->copy)->toBeNull()
        ->and(is_dir($paths->media("{$id}/r1")))->toBeFalse();
});

it('keeps the file being replaced when the working copy is refused', function (): void {
    [$paths, $session] = copyInstallation();
    $id = assetWithCopy($paths, $session, MediaFiles::jpeg(1280, 768));
    $refused = operation($paths, $session, 'assets.replace', [
        'id' => $id,
        'upload' => MediaFiles::upload($paths, $session, 'huge.png', MediaFiles::pngClaiming(9000, 6000)),
        'copy' => MediaFiles::upload($paths, $session, 'copy.jpg', MediaFiles::jpeg(1280, 1000)),
    ]);

    expect(json($refused, 'errors'))->toBe(['copy' => 'proportions'])
        ->and(storedAsset($paths, $id)->revision)->toBe(1)
        ->and(is_file($paths->media("{$id}/r1/copy/huge.jpg")))->toBeTrue()
        ->and(is_dir($paths->media("{$id}/r2")))->toBeFalse();
});

it('tells the panel the largest image the server can process', function (): void {
    [$paths, $session] = copyInstallation();

    expect(json(operation($paths, $session, 'project.settings.get'), 'uploads.maxImagePixels'))->toBeInt();
});

it('backs up working copies, which cannot be made again', function (): void {
    [$paths, $session] = copyInstallation();
    $id = assetWithCopy($paths, $session, MediaFiles::jpeg(1280, 768));
    request('GET', "/media/{$id}/r1/w640/huge.webp", $paths->root);
    $files = (new BackupSources($paths))->list(true);

    expect($files)->toContain("media/{$id}/r1/huge.png", "media/{$id}/r1/copy/huge.jpg")
        ->and($files)->not->toContain("media/{$id}/r1/w640/huge.webp");
});
