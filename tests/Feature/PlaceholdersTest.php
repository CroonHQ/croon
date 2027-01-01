<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Media\DerivedImages;
use Croon\Media\Frame;
use Croon\Media\GdProcessor;
use Croon\Media\ImageLimits;
use Croon\Media\ImageProcessor;
use Croon\Media\ImagickProcessor;
use Croon\Media\Placeholders;
use Croon\Paths;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * An installation with an admin, signed in; returns its paths and session.
 *
 * @return array{0: Paths, 1: string}
 */
function placeholderInstallation(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    return [$paths, signIn($paths)];
}

function storedPlaceholder(Paths $paths, string $id): ?string
{
    return ((new Container($paths))->assets()->find($id) ?? throw new LogicException('No asset.'))->placeholder;
}

/**
 * A PNG whose pixels are all blue, with an alpha channel: `$alpha` as GD
 * counts it, from 0 (opaque) to 127.
 *
 * @param  int<0, 127>  $alpha
 */
function bluePng(int $alpha): string
{
    $image = imagecreatetruecolor(200, 100) ?: throw new LogicException('GD could not create an image.');
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 20, 20, 220, $alpha));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

it('makes the placeholder of an uploaded image after the response', function (): void {
    [$paths, $session] = placeholderInstallation();
    $id = MediaFiles::asset($paths, $session, 'photo.jpg', MediaFiles::jpeg(400, 200));
    $before = storedPlaceholder($paths, $id);
    $container = testContainer($paths);
    $container->assets();
    $container->afterResponse(detached: false, admin: true);
    $placeholder = (string) storedPlaceholder($paths, $id);
    $bytes = (string) base64_decode(substr($placeholder, strlen('data:image/webp;base64,')), true);
    $size = getimagesizefromstring($bytes);

    expect($before)->toBeNull()
        ->and($placeholder)->toStartWith('data:image/webp;base64,')
        ->and(strlen($placeholder))->toBeLessThan(600)
        ->and($size === false ? null : [$size[0], $size[1], $size['mime']])->toBe([20, 10, 'image/webp'])
        ->and(is_file($paths->storage('placeholder')))->toBeFalse();
});

it('makes none while a site waits for the response', function (): void {
    [$paths, $session] = placeholderInstallation();
    $id = MediaFiles::asset($paths, $session, 'photo.jpg', MediaFiles::jpeg());
    $container = testContainer($paths);
    $container->assets();
    $container->afterResponse(detached: false, admin: false);

    expect(storedPlaceholder($paths, $id))->toBeNull();
});

it('makes those of images already stored in batches, one request at a time', function (): void {
    [$paths, $session] = placeholderInstallation();
    MediaFiles::asset($paths, $session, 'one.jpg', MediaFiles::jpeg(40, 30));
    MediaFiles::asset($paths, $session, 'two.jpg', MediaFiles::jpeg(50, 30));
    MediaFiles::asset($paths, $session, 'three.jpg', MediaFiles::jpeg(60, 30));
    MediaFiles::asset($paths, $session, 'notes.txt', 'Not an image.');
    $placeholders = testContainer($paths)->placeholders();
    $first = $placeholders->makePending(0);
    $lock = fopen($paths->storage('placeholder.lock'), 'c') ?: throw new LogicException('No lock.');
    flock($lock, LOCK_EX);
    $locked = $placeholders->makePending(60);
    fclose($lock);

    expect($first)->toBe(1)
        ->and($locked)->toBe(0)
        ->and($placeholders->makePending(60))->toBe(2)
        ->and($placeholders->makePending(60))->toBe(0);
});

it('gives none to an image that shows what is behind it', function (ImageProcessor $processor): void {
    [$paths, $session] = placeholderInstallation();
    $clear = MediaFiles::asset($paths, $session, 'clear.png', bluePng(60));
    $opaque = MediaFiles::asset($paths, $session, 'opaque.png', bluePng(0));
    $svg = MediaFiles::asset($paths, $session, 'logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><circle r="4"/></svg>');
    $container = new Container($paths);
    $derived = new DerivedImages($processor, new ImageLimits(), $container->mediaFiles());
    $tried = (new Placeholders($container->assets(), $derived, $paths->storage('placeholder')))->makePending(60);

    expect($tried)->toBe(3)
        ->and(storedPlaceholder($paths, $clear))->toBeNull()
        ->and(storedPlaceholder($paths, $opaque))->toStartWith('data:image/webp;base64,')
        ->and(storedPlaceholder($paths, $svg))->toBeNull();
})->with(static fn(): array => [
    'GD' => [new GdProcessor()],
    ...(extension_loaded('imagick') ? ['Imagick' => [new ImagickProcessor()]] : []),
]);

it('tries an image it cannot read once, and goes on with the rest', function (): void {
    [$paths, $session] = placeholderInstallation();
    $good = MediaFiles::asset($paths, $session, 'good.jpg', MediaFiles::jpeg());
    $broken = MediaFiles::asset($paths, $session, 'broken.jpg', MediaFiles::jpeg(50, 50));
    $container = new Container($paths);
    // A processor that cannot read the one 50 pixels wide.
    $processor = new readonly class (new GdProcessor()) implements ImageProcessor {
        public function __construct(private ImageProcessor $processor) {}

        public function reads(string $mime): bool
        {
            return $this->processor->reads($mime);
        }

        public function writes(): array
        {
            return $this->processor->writes();
        }

        public function render(string $source, string $mime, int $orientation, Frame $frame, string $format, string $destination): void
        {
            if ($frame->width === 50) {
                throw new RuntimeException('The image could not be read.');
            }

            $this->processor->render($source, $mime, $orientation, $frame, $format, $destination);
        }
    };
    $placeholders = new Placeholders($container->assets(), new DerivedImages($processor, new ImageLimits(), $container->mediaFiles()), $paths->storage('placeholder'));

    expect($placeholders->makePending(60))->toBe(2)
        ->and($placeholders->makePending(60))->toBe(0)
        ->and(storedPlaceholder($paths, $broken))->toBeNull()
        ->and(storedPlaceholder($paths, $good))->not->toBeNull();
});

it('waits for an image whose file is not there yet, without holding back the rest', function (): void {
    [$paths, $session] = placeholderInstallation();
    $good = MediaFiles::asset($paths, $session, 'good.jpg', MediaFiles::jpeg());
    $late = MediaFiles::asset($paths, $session, 'late.jpg', MediaFiles::jpeg(50, 50));
    $file = $paths->media("{$late}/r1/late.jpg");
    rename($file, $file . '.away');
    $placeholders = testContainer($paths)->placeholders();
    $first = $placeholders->makePending(0);
    $waiting = $placeholders->makePending(60);
    rename($file . '.away', $file);

    expect($first)->toBe(1)
        ->and(storedPlaceholder($paths, $good))->not->toBeNull()
        ->and($waiting)->toBe(0)
        ->and($placeholders->makePending(60))->toBe(1)
        ->and(storedPlaceholder($paths, $late))->not->toBeNull();
});

it('waits for a file that is still arriving', function (string $copy): void {
    [$paths, $session] = placeholderInstallation();
    $id = $copy === ''
        ? MediaFiles::asset($paths, $session, 'photo.jpg', MediaFiles::jpeg(400, 200))
        : jsonText(MediaFiles::create($paths, $session, 'photo.png', MediaFiles::pngClaiming(10_000, 6000), [
            'copy' => MediaFiles::upload($paths, $session, $copy, str_ends_with($copy, '.png') ? MediaFiles::png(400, 240) : MediaFiles::jpeg(400, 240)),
        ]), 'asset.id');
    $file = $paths->media("{$id}/r1/" . ($copy === '' ? 'photo.jpg' : 'copy/photo.' . pathinfo($copy, PATHINFO_EXTENSION)));
    $bytes = (string) file_get_contents($file);
    file_put_contents($file, substr($bytes, 0, intdiv(strlen($bytes), 2)));
    $placeholders = testContainer($paths)->placeholders();
    $waiting = $placeholders->makePending(60);
    file_put_contents($file, $bytes);

    expect($waiting)->toBe(0)
        ->and($placeholders->makePending(60))->toBe(1)
        ->and(storedPlaceholder($paths, $id))->not->toBeNull();
})->with(['the original' => '', 'a JPEG working copy' => 'copy.jpg', 'a PNG working copy' => 'copy.png']);

it('goes on with the rest when it cannot look for a file', function (): void {
    [$paths, $session] = placeholderInstallation();
    $good = MediaFiles::asset($paths, $session, 'good.jpg', MediaFiles::jpeg());
    $stuck = MediaFiles::asset($paths, $session, 'stuck.jpg', MediaFiles::jpeg(50, 50));
    // As a version before revisions kept it, where its revision's folder cannot be made.
    rename($paths->media("{$stuck}/r1/stuck.jpg"), $paths->media("{$stuck}/stuck.jpg"));
    rmdir($paths->media("{$stuck}/r1"));
    touch($paths->media("{$stuck}/r1"));

    // PHP warns about the folder, as expected.
    set_error_handler(static fn(): bool => true);

    try {
        $tried = testContainer($paths)->placeholders()->makePending(60);
    } finally {
        restore_error_handler();
    }

    expect($tried)->toBe(1)
        ->and(storedPlaceholder($paths, $good))->not->toBeNull();
});

it('reaches an image older than a hundred whose files are missing', function (): void {
    [$paths, $session] = placeholderInstallation();
    $good = MediaFiles::asset($paths, $session, 'good.jpg', MediaFiles::jpeg());
    $container = testContainer($paths);
    $connection = $container->connection();
    $table = $connection->table('assets');
    $others = implode(', ', array_diff(array_keys($connection->fetchAll("SELECT * FROM {$table}")[0]), ['id']));

    for ($number = 0; $number < 250; $number++) {
        $connection->execute(
            "INSERT INTO {$table} (id, {$others}) SELECT :copy, {$others} FROM {$table} WHERE id = :id",
            ['copy' => sprintf('ffffffff-0000-7000-8000-%012d', $number), 'id' => $good],
        );
    }

    expect($container->placeholders()->makePending(0))->toBe(1)
        ->and(storedPlaceholder($paths, $good))->not->toBeNull();
});

it('makes it again for a new file, and keeps it when only texts or the focal point change', function (): void {
    [$paths, $session] = placeholderInstallation();
    $id = MediaFiles::asset($paths, $session, 'photo.jpg', MediaFiles::jpeg());
    testContainer($paths)->placeholders()->makePending(60);
    $first = storedPlaceholder($paths, $id);
    operation($paths, $session, 'assets.update', ['id' => $id, 'alt' => ['en' => 'A photo'], 'focalPoint' => ['x' => 0.2, 'y' => 0.3]]);
    $edited = storedPlaceholder($paths, $id);
    $replaced = operation($paths, $session, 'assets.replace', ['id' => $id, 'upload' => MediaFiles::upload($paths, $session, 'other.png', bluePng(0))]);
    $dropped = storedPlaceholder($paths, $id);
    testContainer($paths)->placeholders()->makePending(60);

    expect($first)->not->toBeNull()
        ->and($edited)->toBe($first)
        ->and($replaced->getStatusCode())->toBe(200)
        ->and($dropped)->toBeNull()
        ->and(storedPlaceholder($paths, $id))->not->toBeNull()
        ->and(storedPlaceholder($paths, $id))->not->toBe($first);
});

it('serves placeholders only to a site that asks for them', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $content->addField($content->newsModel, ['apiKey' => 'seo', 'type' => 'seo', 'label' => 'SEO']);
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg());
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'cover' => $photo, 'seo' => ['image' => $photo]]);
    testContainer($content->paths)->placeholders()->makePending(60);
    $token = $content->contentToken();
    $placeholder = storedPlaceholder($content->paths, $photo);
    $plain = $content->get("/api/content/news/{$news}", $token);
    $asked = $content->get("/api/content/news/{$news}?placeholders=true", $token);
    $list = $content->get('/api/content/news?placeholders=true', $token);
    $sync = $content->get('/api/sync?placeholders=true', $token);
    $synced = array_column((array) json($sync, 'data'), 'record', 'id')[$news] ?? null;

    expect($placeholder)->not->toBeNull()
        ->and(json($plain, 'data.cover'))->not->toHaveKey('placeholder')
        ->and(json($content->get("/api/content/news/{$news}?placeholders=false", $token), 'data.cover'))->not->toHaveKey('placeholder')
        ->and(json($asked, 'data.cover.placeholder'))->toBe($placeholder)
        ->and(json($asked, 'data.seo.image.id'))->toBe($photo)
        ->and(json($asked, 'data.seo.image'))->not->toHaveKey('placeholder')
        ->and(json($asked, 'data.seo.meta.image.id'))->toBe($photo)
        ->and(json($asked, 'data.seo.meta.image'))->not->toHaveKey('placeholder')
        ->and(json($list, 'data.0.cover.placeholder'))->toBe($placeholder)
        ->and(is_array($synced) && is_array($synced['cover']) ? $synced['cover']['placeholder'] ?? null : null)->toBe($placeholder)
        ->and(json($content->get('/api/content/news?placeholders=yes', $token), 'errors'))->toBe(['placeholders' => 'invalid'])
        ->and(json($content->get('/api/sync?placeholders=yes', $token), 'errors'))->toBe(['placeholders' => 'invalid']);
});
