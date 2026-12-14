<?php

declare(strict_types=1);

use Croon\Http\Controller\MediaController;
use Croon\Media\AssetKind;
use Croon\Media\FileType;
use Croon\Media\FileTypes;
use Croon\Media\ImageStructure;
use Croon\Media\MetadataStripper;
use Croon\Media\UnreadableFile;
use Croon\Paths;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

/**
 * Regression tests from the security review of the media library.
 *
 * @return array{0: Paths, 1: string}
 */
function securedMedia(): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);

    return [$paths, signIn($paths)];
}

/**
 * A PNG chunk with its checksum.
 */
function pngChunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

/**
 * Random bytes from a seeded generator, so test files are noise, as
 * compressed photos are, yet the same on every run.
 */
function noise(int $length, int $seed): string
{
    mt_srand($seed);
    $bytes = '';

    while (strlen($bytes) < $length) {
        $bytes .= pack('N', mt_rand());
    }

    return substr($bytes, 0, $length);
}

/**
 * An RGB PNG of noise, whose compressed data stays as large as its pixels.
 */
function noisePng(int $width, int $height, int $seed): string
{
    $rows = '';
    $pixels = noise($width * $height * 3, $seed);

    for ($y = 0; $y < $height; $y++) {
        $rows .= "\0" . substr($pixels, $y * $width * 3, $width * 3);
    }

    return "\x89PNG\r\n\x1A\n"
        . pngChunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
        . pngChunk('IDAT', (string) gzcompress($rows, 1))
        . pngChunk('IEND', '');
}

it('accepts large photos whose compressed pixels happen to look like markup', function (): void {
    [$paths, $session] = securedMedia();
    $png = noisePng(1400, 1000, 7);
    $image = imagecreatefromstring($png);
    expect($image)->not->toBeFalse();
    ob_start();
    imagejpeg($image ?: throw new LogicException(), null, 100);
    $jpeg = (string) ob_get_clean();

    // Several megabytes of noise hold the byte pairs the markup check looks for.
    expect(strlen($jpeg))->toBeGreaterThan(2_000_000)
        ->and(strlen($png))->toBeGreaterThan(2_000_000)
        ->and(preg_match('/<\?\s|<\?=/', $jpeg . $png))->toBe(1)
        ->and(json(MediaFiles::create($paths, $session, 'noise.jpg', $jpeg), 'asset.mime'))->toBe('image/jpeg')
        ->and(json(MediaFiles::create($paths, $session, 'noise.png', $png), 'asset.mime'))->toBe('image/png');
});

it('still refuses markup in what an image stores outside its pixels', function (string $bytes): void {
    [$paths, $session] = securedMedia();

    expect(json(MediaFiles::create($paths, $session, 'photo.png', $bytes), 'errors'))->toBe(['upload' => 'unsupported_type']);
})->with([
    'a kept PNG chunk' => [substr(MediaFiles::png(), 0, 33) . pngChunk('prIv', '<script>alert(1)</script>') . substr(MediaFiles::png(), 33)],
    'after the end of a PNG' => [MediaFiles::png() . '<?php echo 1;'],
]);

it('refuses a PNG built so that removing a text chunk joins PHP code', function (): void {
    [$paths, $session] = securedMedia();
    $png = MediaFiles::png(8, 8);

    // A private chunk whose checksum ends with `<?`, a text chunk, then bytes whose length field reads `php\n`.
    for ($index = 0; ; $index++) {
        $data = "n{$index}";
        $checksum = pack('N', crc32('prIv' . $data));

        if (substr($checksum, 2) === '<?') {
            break;
        }
    }

    $crafted = substr($png, 0, 33)
        . pack('N', strlen($data)) . 'prIv' . $data . $checksum
        . pngChunk('tEXt', "k\0v")
        . "php\nabcd system(\$_GET['c']); ?>";
    $response = MediaFiles::create($paths, $session, 'joined.png', $crafted);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['upload' => 'invalid_file'])
        ->and(glob($paths->media('*/*')))->toBe([]);
});

it('checks the stored bytes after removing metadata, which joins what was around it', function (): void {
    [$paths, $session] = securedMedia();
    $webp = MediaFiles::webp(16, 16);
    $chunk = static fn(string $type, string $data): string => $type . pack('V', strlen($data)) . $data;
    // Removing the EXIF chunk puts `<scr` right before a chunk named `ipt `.
    $body = substr($webp, 12) . $chunk('ABCD', 'xx<scr') . $chunk('EXIF', "MM\0*") . $chunk('ipt ', '');
    $crafted = 'RIFF' . pack('V', strlen($body) + 4) . 'WEBP' . $body;
    $response = MediaFiles::create($paths, $session, 'joined.webp', $crafted);

    expect(json($response, 'errors'))->toBe(['upload' => 'invalid_file'])
        ->and(glob($paths->media('*/*')))->toBe([]);
});

it('refuses damaged structures as invalid files instead of failing', function (string $bytes): void {
    [$paths, $session] = securedMedia();
    $response = MediaFiles::create($paths, $session, 'damaged.jpg', $bytes);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['upload' => 'invalid_file']);
})->with([
    'an EXIF offset far past its block' => [(static function (): string {
        $exif = "Exif\0\0MM\0\x2A" . pack('N', 0x7FFFFFF0);

        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr(MediaFiles::jpeg(), 2);
    })()],
    'an EXIF directory cut short' => [(static function (): string {
        $exif = "Exif\0\0MM\0\x2A" . pack('N', 8) . pack('n', 40);

        return "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr(MediaFiles::jpeg(), 2);
    })()],
    'a segment longer than the file' => [substr(MediaFiles::jpeg(), 0, 2) . "\xFF\xE0\xFF\xF0" . substr(MediaFiles::jpeg(), 6, 200)],
    'a PNG cut inside a chunk' => [substr(MediaFiles::png(), 0, 60)],
    'a JPEG header without an image' => ["\xFF\xD8\xFF\xE0" . str_repeat('x', 40)],
]);

it('reports damaged structures to the parsers as UnreadableFile, never as PHP errors', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'exif');
    $exif = "Exif\0\0MM\0\x2A" . pack('N', 0x7FFFFFF0);
    file_put_contents($path, "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr(MediaFiles::jpeg(), 2));

    try {
        expect(static fn() => (new MetadataStripper())->orientation($path, new FileType('image/jpeg', 'jpg', AssetKind::Image)))
            ->toThrow(UnreadableFile::class);
        file_put_contents($path, substr(MediaFiles::png(), 0, 45));
        expect(static fn() => (new FileTypes())->detect($path, 'cut.png'))->toThrow(UnreadableFile::class);
    } finally {
        unlink($path);
    }
});

it('limits each person to five pending uploads and twice the largest upload in all', function (): void {
    [$paths, $session] = securedMedia();
    operation($paths, $session, 'project.settings.update', ['maxUploadMb' => 1]);
    $start = static fn(int $size): mixed => json(MediaFiles::send($paths, $session, 'POST', '/api/admin/uploads', json: ['name' => 'a.txt', 'size' => $size]), 'errors');

    expect($start(1_000_000))->toBeNull()
        ->and($start(1_000_000))->toBeNull()
        ->and($start(200_000))->toBe(['size' => 'pending_limit'])
        ->and($start(10))->toBeNull()
        ->and($start(10))->toBeNull()
        ->and($start(10))->toBeNull()
        ->and($start(10))->toBe(['upload' => 'too_many']);
});

it('removes control and bidirectional characters from uploaded names', function (): void {
    [$paths, $session] = securedMedia();
    $started = MediaFiles::send($paths, $session, 'POST', '/api/admin/uploads', json: ['name' => "invoice\u{202E}gpj.exe\u{2066}", 'size' => 3]);
    $invalid = MediaFiles::send($paths, $session, 'POST', '/api/admin/uploads', json: ['name' => "\u{202E}\u{200B}", 'size' => 3]);

    expect(json($started, 'upload.name'))->toBe('invoicegpj.exe')
        ->and(json($invalid, 'errors'))->toBe(['name' => 'required']);
});

it('searches names and alt texts, not the language codes they are stored with', function (): void {
    [$paths, $session] = securedMedia();
    $id = MediaFiles::asset($paths, $session, 'Photo.png', MediaFiles::png());
    operation($paths, $session, 'assets.update', ['id' => $id, 'alt' => ['en' => 'Crème brûlée']]);
    $search = static fn(string $text): mixed => json(operation($paths, $session, 'assets.list', ['search' => $text]), 'total');

    expect($search('en'))->toBe(0)
        ->and($search('alt'))->toBe(0)
        ->and($search('CREME BRULEE'))->toBe(1)
        ->and($search('photo'))->toBe(1);
});

it('keeps media management to roles that also manage content', function (): void {
    [$paths, $session] = securedMedia();
    $response = operation($paths, $session, 'roles.create', [
        'name' => 'Uploaders',
        'permissions' => ['media.manage'],
        'scope' => ['models' => null, 'locales' => null],
    ]);

    expect(json($response, 'errors'))->toBe(['permissions' => 'requires_content']);
});

it('serves derived images by revision, so one made for an earlier revision never stands for the current one', function (): void {
    [$paths, $session] = securedMedia();
    $id = MediaFiles::asset($paths, $session, 'photo.jpg', MediaFiles::jpeg(400, 300));
    request('GET', "/media/{$id}/r1/w160/photo.webp", $paths->root);
    // A request still making a size, with its lock, when the focal point moves.
    touch($paths->media("{$id}/r1/w160/photo.webp.lock"));
    $moved = operation($paths, $session, 'assets.update', ['id' => $id, 'focalPoint' => ['x' => 0.1, 'y' => 0.1]]);
    $old = request('GET', "/media/{$id}/r1/w160/photo.webp", $paths->root);
    $current = request('GET', "/media/{$id}/r2/w160/photo.webp", $paths->root);

    expect($moved->getStatusCode())->toBe(200)
        ->and(is_file($paths->media("{$id}/r1/w160/photo.webp")))->toBeFalse()
        ->and($old->getStatusCode())->toBe(301)
        ->and($old->headers->get('Location'))->toBe("/media/{$id}/r2/w160/photo.webp")
        ->and($current->getStatusCode())->toBe(200)
        ->and($current->headers->get('Cache-Control'))->toContain('immutable')
        ->and($current->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($old->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and(is_file($paths->media("{$id}/r2/w160/photo.webp")))->toBeTrue();
});

it('ships web server rules that run nothing, download documents, keep SVG inert, and need no conditional blocks', function (): void {
    $rules = (string) file_get_contents(dirname(__DIR__, 2) . '/media/.htaccess');

    expect($rules)->toContain('php_flag engine off')
        ->and($rules)->toContain('Header set Content-Disposition "attachment"')
        ->and($rules)->toContain('docm|xlsm|pptm|odt|ods|odp|zip|bin)$')
        ->and($rules)->toContain('Header set Content-Security-Policy "' . MediaController::SVG_POLICY . '"')
        ->and($rules)->toContain('AddCharset utf-8 .txt .csv .vtt .srt')
        ->and($rules)->toContain('AddType text/vtt .vtt')
        ->and($rules)->toContain('immutable')
        ->and($rules)->toContain('Header set Access-Control-Allow-Origin "*"')
        ->and($rules)->not->toMatch('/<If\s/');
});

/**
 * An ISO media box.
 */
function isoBox(string $type, string $body): string
{
    return pack('N', strlen($body) + 8) . $type . $body;
}

/**
 * A JPEG with a short video appended, as phones store motion photos: an
 * `ftyp`, a `moov`, and `$mdat` as the video's media data.
 */
function motionPhoto(string $mdat, string $moov = "\0\0\0\0mvhd"): string
{
    return MediaFiles::jpeg(64, 48) . isoBox('ftyp', 'isom' . pack('N', 512) . 'isommp42') . isoBox('moov', $moov) . isoBox('mdat', $mdat);
}

it('accepts motion photos, whose appended video holds random media data', function (int $seed): void {
    [$paths, $session] = securedMedia();
    $photo = motionPhoto(noise(3_145_728, $seed));

    expect(preg_match('/<\?\s|<\?=|<\?php/', $photo))->toBe(1)
        ->and(json(MediaFiles::create($paths, $session, 'motion.jpg', $photo), 'asset.mime'))->toBe('image/jpeg');
})->with([[11], [12], [13], [14], [15]]);

it('refuses markup in the boxes of an appended video outside its media data', function (): void {
    [$paths, $session] = securedMedia();
    $photo = motionPhoto(noise(4096, 3), isoBox('udta', '<script>alert(document.cookie)</script>'));

    expect(json(MediaFiles::create($paths, $session, 'motion.jpg', $photo), 'errors'))->toBe(['upload' => 'unsupported_type']);
});

it('reads at most a bounded part of what follows an image', function (string $trailer, int $limit): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'trailer');
    file_put_contents($path, MediaFiles::jpeg(64, 48) . $trailer);

    try {
        expect(strlen((new ImageStructure())->keptBytes($path, 'image/jpeg')))->toBeLessThan($limit);
    } finally {
        unlink($path);
    }
})->with([
    'data that is not a video' => [str_repeat('A', 8_388_608), 70_000],
    'a video with a large box besides its media data' => [isoBox('ftyp', 'isom') . isoBox('free', str_repeat('B', 5_242_880)), 1_100_000],
]);

it('moves every address of a file to its current revision, and serves originals stored before revisions', function (): void {
    [$paths, $session] = securedMedia();
    $id = MediaFiles::asset($paths, $session, 'old.jpg', MediaFiles::jpeg(400, 300));
    $replaced = operation($paths, $session, 'assets.replace', ['id' => $id, 'upload' => MediaFiles::upload($paths, $session, 'New.jpg', MediaFiles::jpeg(500, 300))]);
    $location = static fn(string $uri): array => [
        request('GET', $uri, $paths->root)->getStatusCode(),
        request('GET', $uri, $paths->root)->headers->get('Location'),
    ];

    expect(json($replaced, 'asset.url'))->toBe("media/{$id}/r2/new.jpg")
        ->and($location("/media/{$id}/r1/old.jpg"))->toBe([301, "/media/{$id}/r2/new.jpg"])
        ->and($location("/media/{$id}/old.jpg"))->toBe([301, "/media/{$id}/r2/new.jpg"])
        ->and($location("/media/{$id}/r1/w160/old.webp"))->toBe([301, "/media/{$id}/r2/w160/new.webp"]);

    // An original stored before revisions were part of the path moves on its first request.
    rename($paths->media("{$id}/r2/new.jpg"), $paths->media("{$id}/new.jpg"));
    $served = request('GET', "/media/{$id}/r2/new.jpg", $paths->root);

    expect($served->getStatusCode())->toBe(200)
        ->and($served->headers->get('Cache-Control'))->toContain('immutable')
        ->and($served->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($served->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and(is_file($paths->media("{$id}/r2/new.jpg")))->toBeTrue()
        ->and(is_file($paths->media("{$id}/new.jpg")))->toBeFalse();
});

it('serves a document PHP has to find as a download', function (): void {
    [$paths, $session] = securedMedia();
    $id = MediaFiles::asset($paths, $session, 'Guide.pdf', "%PDF-1.4\n%%EOF\n");
    rename($paths->media("{$id}/r1/guide.pdf"), $paths->media("{$id}/guide.pdf"));
    $served = request('GET', "/media/{$id}/r1/guide.pdf", $paths->root);

    expect($served->getStatusCode())->toBe(200)
        ->and($served->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($served->headers->get('Content-Disposition'))->toStartWith('attachment');
});

it('keeps a file of no known type under a harmless name and serves it only as a download', function (): void {
    [$paths, $session] = securedMedia();
    $bytes = "glTF\x02\0\0\0" . str_repeat("\0", 32);
    $created = MediaFiles::create($paths, $session, 'Armchair Món.glb', $bytes);
    $id = jsonText($created, 'asset.id');

    expect(json($created, 'asset'))->toMatchArray(['kind' => 'file', 'mime' => 'application/octet-stream', 'file' => 'armchair-mon.glb', 'url' => "media/{$id}/r1/armchair-mon.glb", 'thumbnail' => null])
        ->and(scandir($paths->media("{$id}/r1")))->toBe(['.', '..', 'file.bin']);

    $served = request('GET', "/media/{$id}/r1/armchair-mon.glb", $paths->root);

    expect($served->getStatusCode())->toBe(200)
        ->and($served->headers->get('Content-Type'))->toBe('application/octet-stream')
        ->and($served->headers->get('Content-Disposition'))->toBe('attachment; filename=armchair-mon.glb')
        ->and($served->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($served->headers->get('Access-Control-Allow-Origin'))->toBe('*');

    // A page's address does not end as one, which web servers may refuse or open.
    $page = jsonText(MediaFiles::create($paths, $session, 'Report.html', '<script>alert(1)</script>'), 'asset.id');
    $download = request('GET', "/media/{$page}/r1/report.html.bin", $paths->root);

    expect(json(operation($paths, $session, 'assets.get', ['id' => $page]), 'asset'))->toMatchArray(['kind' => 'file', 'file' => 'report.html', 'url' => "media/{$page}/r1/report.html.bin"])
        ->and(scandir($paths->media("{$page}/r1")))->toBe(['.', '..', 'file.bin'])
        ->and($download->headers->get('Content-Type'))->toBe('application/octet-stream')
        ->and($download->headers->get('Content-Disposition'))->toBe('attachment; filename=report.html')
        ->and($download->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and(request('GET', "/media/{$page}/r1/report.html", $paths->root)->headers->get('Location'))->toBe("/media/{$page}/r1/report.html.bin");

    // Replacing it makes a new revision, and the earlier address leads to it.
    $replaced = operation($paths, $session, 'assets.replace', ['id' => $id, 'upload' => MediaFiles::upload($paths, $session, 'sofa.usdz', $bytes . 'x')]);

    expect(json($replaced, 'asset.url'))->toBe("media/{$id}/r2/sofa.usdz")
        ->and(is_file($paths->media("{$id}/r1/file.bin")))->toBeFalse()
        ->and(request('GET', "/media/{$id}/r1/armchair-mon.glb", $paths->root)->headers->get('Location'))->toBe("/media/{$id}/r2/sofa.usdz")
        ->and(json(operation($paths, $session, 'assets.replace', ['id' => $id, 'upload' => MediaFiles::upload($paths, $session, 'guide.pdf', "%PDF-1.4\n%%EOF\n")]), 'errors'))->toBe(['upload' => 'kind_mismatch']);
});

it('serves captions as text a track may read, not as a download', function (): void {
    [$paths, $session] = securedMedia();
    $id = MediaFiles::asset($paths, $session, 'Talk.vtt', "WEBVTT\n\n00:00.000 --> 00:02.000\nHello\n");
    $served = request('GET', "/media/{$id}/r1/talk.vtt", $paths->root);

    expect(is_file($paths->media("{$id}/r1/talk.vtt")))->toBeTrue()
        ->and($served->headers->get('Content-Type'))->toStartWith('text/vtt')
        ->and($served->headers->get('Content-Disposition'))->toBeNull()
        ->and($served->headers->get('Access-Control-Allow-Origin'))->toBe('*');
});

it('serves an SVG PHP has to find with a policy that runs and loads nothing', function (): void {
    [$paths, $session] = securedMedia();
    $id = MediaFiles::asset($paths, $session, 'icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><circle r="8"/></svg>');
    $served = request('GET', "/media/{$id}/r1/icon.svg", $paths->root);

    expect($served->getStatusCode())->toBe(200)
        ->and($served->headers->get('Content-Type'))->toBe('image/svg+xml')
        ->and($served->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; style-src 'unsafe-inline'; sandbox")
        ->and($served->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($served->headers->get('Content-Disposition'))->toBeNull();
});

it('refuses an SVG that is not well formed as an invalid file', function (): void {
    [$paths, $session] = securedMedia();

    expect(json(MediaFiles::create($paths, $session, 'broken.svg', '<svg xmlns="http://www.w3.org/2000/svg"><path></svg>'), 'errors'))->toBe(['upload' => 'invalid_file'])
        ->and(glob($paths->media('*')))->toBe([]);
});
