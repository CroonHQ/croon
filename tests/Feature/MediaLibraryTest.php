<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Media\AssetKind;
use Croon\Media\FileType;
use Croon\Media\MetadataStripper;
use Croon\Media\Upload;
use Croon\Operations\OperationConflict;
use Croon\Paths;
use Croon\Tests\Support\FrozenClock;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * An installation with an admin, signed in; returns its paths and session.
 *
 * @return array{0: Paths, 1: string}
 */
function mediaInstallation(Role $role = Role::Admin): array
{
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, $role);

    return [$paths, signIn($paths)];
}

/**
 * Adds a person with a custom role of `$permissions` (every model and
 * language) and returns their session.
 *
 * @param  list<string>  $permissions
 */
function mediaRoleSession(Paths $paths, string $admin, array $permissions, string $email): string
{
    $role = jsonText(operation($paths, $admin, 'roles.create', [
        'name' => 'Role ' . $email,
        'permissions' => $permissions,
        'scope' => ['models' => null, 'locales' => null],
    ]), 'role.id');
    createUser($paths, $role, $email);

    return signIn($paths, $email);
}

it('uploads a file in chunks, resumes it, and adds it to the library', function (): void {
    [$paths, $session] = mediaInstallation();
    $jpeg = MediaFiles::jpeg(400, 300);
    $started = MediaFiles::send($paths, $session, 'POST', '/api/admin/uploads', json: ['name' => 'Sunset Món.JPG', 'size' => strlen($jpeg)]);
    $id = jsonText($started, 'upload.id');
    $half = intdiv(strlen($jpeg), 2);

    $first = MediaFiles::chunk($paths, $session, $id, 0, substr($jpeg, 0, $half));
    $wrongOffset = MediaFiles::chunk($paths, $session, $id, 0, substr($jpeg, $half));
    $status = MediaFiles::send($paths, $session, 'GET', "/api/admin/uploads/{$id}");
    $early = operation($paths, $session, 'assets.create', ['upload' => $id]);
    $second = MediaFiles::chunk($paths, $session, $id, $half, substr($jpeg, $half));
    $created = operation($paths, $session, 'assets.create', ['upload' => $id]);
    $asset = (array) json($created, 'asset');
    $assetId = jsonText($created, 'asset.id');

    expect($started->getStatusCode())->toBe(200)
        ->and(json($started, 'chunkBytes'))->toBeInt()
        ->and(json($first, 'upload.received'))->toBe($half)
        ->and($wrongOffset->getStatusCode())->toBe(422)
        ->and(json($wrongOffset, 'errors'))->toBe(['offset' => 'mismatch'])
        ->and(json($status, 'upload'))->toBe(['id' => $id, 'name' => 'Sunset Món.JPG', 'size' => strlen($jpeg), 'received' => $half])
        ->and(json($early, 'errors'))->toBe(['upload' => 'incomplete'])
        ->and(json($second, 'upload.received'))->toBe(strlen($jpeg))
        ->and($created->getStatusCode())->toBe(200)
        ->and($asset)->toMatchArray([
            'kind' => 'image',
            'mime' => 'image/jpeg',
            'name' => 'Sunset Món.JPG',
            'file' => 'sunset-mon.jpg',
            'width' => 400,
            'height' => 300,
            'focalPoint' => null,
            'formats' => ['webp', 'jpg'],
        ])
        ->and($asset['url'])->toBe("media/{$assetId}/r1/sunset-mon.jpg")
        ->and($asset['thumbnail'])->toBe("media/{$assetId}/r1/w320/sunset-mon.webp")
        ->and(is_file($paths->media("{$assetId}/r1/sunset-mon.jpg")))->toBeTrue()
        // The upload is used up.
        ->and(MediaFiles::send($paths, $session, 'GET', "/api/admin/uploads/{$id}")->getStatusCode())->toBe(404)
        ->and(glob($paths->storage('uploads-tmp/*')))->toBe([]);
});

it('keeps uploads to the project\'s size limit and to whoever started them', function (): void {
    [$paths, $session] = mediaInstallation();
    operation($paths, $session, 'project.settings.update', ['maxUploadMb' => 1]);
    $tooLarge = MediaFiles::send($paths, $session, 'POST', '/api/admin/uploads', json: ['name' => 'big.mp4', 'size' => 1_048_577]);
    $id = MediaFiles::upload($paths, $session, 'small.png', MediaFiles::png());
    $other = mediaRoleSession($paths, $session, ['content.manage', 'media.manage'], 'grace@example.com');
    $started = jsonText(MediaFiles::send($paths, $session, 'POST', '/api/admin/uploads', json: ['name' => 'a.txt', 'size' => 4]), 'upload.id');
    $overflow = MediaFiles::chunk($paths, $session, $started, 0, 'hello');

    expect($tooLarge->getStatusCode())->toBe(422)
        ->and(json($tooLarge, 'errors'))->toBe(['size' => 'too_large'])
        ->and(json($overflow, 'errors'))->toBe(['chunk' => 'too_large'])
        ->and(MediaFiles::send($paths, $other, 'GET', "/api/admin/uploads/{$id}")->getStatusCode())->toBe(404)
        ->and(json(operation($paths, $other, 'assets.create', ['upload' => $id]), 'errors'))->toBe(['upload' => 'unknown'])
        ->and(MediaFiles::send($paths, $session, 'DELETE', "/api/admin/uploads/{$id}")->getStatusCode())->toBe(204)
        ->and(json(operation($paths, $session, 'assets.create', ['upload' => $id]), 'errors'))->toBe(['upload' => 'unknown'])
        ->and(json(operation($paths, $session, 'project.settings.get'), 'settings.maxUploadMb'))->toBe(1)
        ->and(json(operation($paths, $session, 'project.settings.update', ['maxUploadMb' => 4096]), 'errors'))->toBe(['maxUploadMb' => 'invalid']);
});

it('removes uploads abandoned for a day when another starts', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $clock = new FrozenClock(new DateTimeImmutable('2026-11-16 10:00:00'));
    $uploads = (new Container($paths, $clock))->uploads();
    $old = $uploads->start('old.txt', 10, 'actor', 100);
    touch($uploads->path($old), strtotime('2026-11-15 09:00:00'));
    touch(dirname($uploads->path($old)) . "/{$old->id}.json", strtotime('2026-11-15 09:00:00'));
    $recent = $uploads->start('recent.txt', 10, 'actor', 100);
    $uploads->start('new.txt', 10, 'actor', 100);

    expect($uploads->find($old->id, 'actor'))->toBeNull()
        ->and($uploads->find($recent->id, 'actor'))->not->toBeNull();
});

it('accepts images, documents, audio, and video, typed by their content', function (string $name, string $bytes, string $kind, string $mime, string $file): void {
    [$paths, $session] = mediaInstallation();
    $response = MediaFiles::create($paths, $session, $name, $bytes);

    expect($response->getStatusCode())->toBe(200, (string) $response->getContent())
        ->and(json($response, 'asset'))->toMatchArray(['kind' => $kind, 'mime' => $mime, 'file' => $file]);
})->with([
    'PNG named as JPEG' => ['logo.jpg', MediaFiles::png(), 'image', 'image/png', 'logo.png'],
    'WebP' => ['photo.webp', MediaFiles::webp(), 'image', 'image/webp', 'photo.webp'],
    'GIF' => ['anim.gif', "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;", 'image', 'image/gif', 'anim.gif'],
    'PDF' => ['Annual report.pdf', "%PDF-1.7\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n", 'document', 'application/pdf', 'annual-report.pdf'],
    'plain text' => ['notes', "Hello, món!\nSecond line.\n", 'document', 'text/plain', 'notes.txt'],
    'CSV' => ['prices.csv', "name,price\nTea,3\n", 'document', 'text/csv', 'prices.csv'],
    'MP3' => ['song.mp3', 'ID3' . str_repeat("\0", 64), 'audio', 'audio/mpeg', 'song.mp3'],
    'M4A' => ['voice.m4a', "\0\0\0\x20ftypM4A \0\0\0\0M4A mp42isom" . str_repeat("\0", 32), 'audio', 'audio/mp4', 'voice.m4a'],
    'Ogg' => ['sound.ogg', 'OggS' . str_repeat("\0", 60), 'audio', 'audio/ogg', 'sound.ogg'],
    'MP4' => ['clip.mov', "\0\0\0\x18ftypisom\0\0\0\0isommp41" . str_repeat("\0", 32), 'video', 'video/mp4', 'clip.mp4'],
    'WebM' => ['clip.webm', "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\x82\x84webm" . str_repeat("\0", 32), 'video', 'video/webm', 'clip.webm'],
]);

it('accepts Office, OpenDocument, and ZIP files as downloads', function (): void {
    [$paths, $session] = mediaInstallation();
    $docx = MediaFiles::zip(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>']);
    $docm = MediaFiles::zip(['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>', 'word/vbaProject.bin' => 'Attribute VB_Name']);
    $odt = MediaFiles::zip(['mimetype' => 'application/vnd.oasis.opendocument.text', 'content.xml' => '<office:document-content/>', 'Basic/Standard/Module1.xml' => '<script:module/>']);
    $plainZip = MediaFiles::zip(['readme.txt' => 'Hello']);

    expect(json(MediaFiles::create($paths, $session, 'Letter.docx', $docx), 'asset.file'))->toBe('letter.docx')
        ->and(json(MediaFiles::create($paths, $session, 'Invoice.docx', $docm), 'asset'))->toMatchArray(['kind' => 'document', 'mime' => 'application/vnd.ms-word.document.macroEnabled.12', 'file' => 'invoice.docm'])
        ->and(json(MediaFiles::create($paths, $session, 'Letter.odt', $odt), 'asset.mime'))->toBe('application/vnd.oasis.opendocument.text')
        ->and(json(MediaFiles::create($paths, $session, 'archive.docx', $plainZip), 'asset'))->toMatchArray(['kind' => 'document', 'mime' => 'application/zip', 'file' => 'archive.zip']);
})->skip(! class_exists(ZipArchive::class), 'Needs the zip extension to make the archives.');

it('accepts SVG icons as images, sanitized and served as they are', function (): void {
    [$paths, $session] = mediaInstallation();
    $icon = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" onload="alert(1)"><script>alert(1)</script><path d="M2 2h20v20H2z" fill="#c00"/></svg>';
    $response = MediaFiles::create($paths, $session, 'Icon.svg', $icon);
    $asset = json($response, 'asset');
    $id = jsonText($response, 'asset.id');
    $stored = (string) file_get_contents($paths->media("{$id}/r1/icon.svg"));

    expect($asset)->toMatchArray(['kind' => 'image', 'mime' => 'image/svg+xml', 'file' => 'icon.svg', 'width' => 24, 'height' => 24, 'formats' => [], 'thumbnail' => "media/{$id}/r1/icon.svg", 'size' => strlen($stored)])
        ->and($stored)->toContain('<path d="M2 2h20v20H2z" fill="#c00"/>')
        ->and($stored)->not->toContain('script')
        ->and($stored)->not->toContain('onload');

    // Sizes are never made from it: their addresses lead to the original.
    $variant = request('GET', "/media/{$id}/r1/w160/icon.webp", $paths->root);

    expect($variant->getStatusCode())->toBe(302)
        ->and($variant->headers->get('Location'))->toBe("/media/{$id}/r1/icon.svg");
});

it('refuses scripts, markup, executables, and polyglots, whatever their name says', function (string $name, string $bytes): void {
    [$paths, $session] = mediaInstallation();
    $response = MediaFiles::create($paths, $session, $name, $bytes);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['upload' => 'unsupported_type'])
        ->and(glob($paths->media('*')))->toBe([]);
})->with([
    'PHP named as an image' => ['photo.jpg', "<?php echo 'hacked';"],
    'SVG with entities (XXE)' => ['icon.svg', '<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg"><text>&x;</text></svg>'],
    'HTML' => ['page.txt', "<!doctype html><html><body>Hi</body></html>"],
    'shell script' => ['run.txt', "#!/bin/sh\nrm -rf /\n"],
    'Windows executable' => ['setup.pdf', "MZ\x90\x00\x03" . str_repeat("\0", 64)],
    'JPEG with PHP inside' => ['photo.jpg', MediaFiles::jpeg() . '<?php system($_GET["c"]); ?>'],
    'PNG with a script inside' => ['photo.png', MediaFiles::png() . '<script>alert(document.cookie)</script>'],
    'text that is not UTF-8' => ['latin.txt', "Caf\xE9 cr\xE8me"],
]);

it('strips location and personal metadata from photos and keeps their orientation', function (): void {
    [$paths, $session] = mediaInstallation();
    $photo = MediaFiles::create($paths, $session, 'phone.jpg', MediaFiles::jpegWithMetadata(6, 80, 40));
    $asset = (array) json($photo, 'asset');
    $photoId = jsonText($photo, 'asset.id');
    $stored = (string) file_get_contents($paths->media("{$photoId}/r1/phone.jpg"));
    $author = MediaFiles::create($paths, $session, 'author.png', MediaFiles::pngWithMetadata());
    $png = (array) json($author, 'asset');
    $storedPng = (string) file_get_contents($paths->media(jsonText($author, 'asset.id') . '/r1/author.png'));
    $type = new FileType('image/jpeg', 'jpg', AssetKind::Image);

    expect($stored)->not->toContain('GPSLatitude')
        ->and($stored)->not->toContain('Ada Lovelace')
        ->and((new MetadataStripper())->orientation($paths->media("{$photoId}/r1/phone.jpg"), $type))->toBe(6)
        // Turned the right way up, the photo is taller than wide.
        ->and([$asset['width'], $asset['height']])->toBe([40, 80])
        ->and(getimagesizefromstring($stored))->not->toBeFalse()
        ->and($storedPng)->not->toContain('Ada Lovelace')
        ->and($storedPng)->not->toContain('GPSLatitude')
        ->and(getimagesizefromstring($storedPng))->not->toBeFalse()
        ->and($png['size'])->toBe(strlen($storedPng));
});

it('offers the asset a duplicate upload already is', function (): void {
    [$paths, $session] = mediaInstallation();
    $png = MediaFiles::png();
    $first = jsonText(MediaFiles::create($paths, $session, 'a.png', $png), 'asset.id');
    $upload = MediaFiles::upload($paths, $session, 'b.png', $png);
    $duplicate = operation($paths, $session, 'assets.create', ['upload' => $upload]);
    $kept = operation($paths, $session, 'assets.create', ['upload' => $upload, 'allowDuplicate' => true]);

    expect($duplicate->getStatusCode())->toBe(409)
        ->and(body($duplicate))->toMatchArray(['reason' => 'duplicate', 'assetId' => $first])
        ->and($kept->getStatusCode())->toBe(200)
        ->and(json($kept, 'asset.id'))->not->toBe($first)
        ->and(json(operation($paths, $session, 'assets.list'), 'total'))->toBe(2);
});

it('lists, searches, filters, and sorts the library', function (): void {
    [$paths, $session] = mediaInstallation();
    $sunset = MediaFiles::asset($paths, $session, 'Sunset.jpg', MediaFiles::jpeg());
    $report = MediaFiles::asset($paths, $session, 'Report.pdf', "%PDF-1.4\n%%EOF\n");
    $beach = MediaFiles::asset($paths, $session, 'Beach.png', MediaFiles::png());
    operation($paths, $session, 'assets.update', ['id' => $beach, 'alt' => ['en' => 'Platja d\'Aro at dawn']]);
    $ids = static fn(array $input): array => array_column(
        (array) json(operation($paths, $session, 'assets.list', array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY)), 'assets'),
        'id',
    );

    expect($ids([]))->toBe([$beach, $report, $sunset])
        ->and($ids(['sort' => 'oldest']))->toBe([$sunset, $report, $beach])
        ->and($ids(['sort' => 'name']))->toBe([$beach, $report, $sunset])
        ->and($ids(['sort' => 'largest']))->toBe([$sunset, $beach, $report])
        ->and($ids(['sort' => 'newest']))->toBe([$beach, $report, $sunset])
        ->and($ids(['sort' => '-createdAt']))->toBe([$beach, $report, $sunset])
        ->and($ids(['sort' => 'createdAt']))->toBe([$sunset, $report, $beach])
        ->and($ids(['sort' => '-name']))->toBe([$sunset, $report, $beach])
        // application/pdf, image/jpeg, image/png.
        ->and($ids(['sort' => 'type']))->toBe([$report, $sunset, $beach])
        ->and($ids(['sort' => '-type']))->toBe([$beach, $sunset, $report])
        ->and($ids(['sort' => 'size']))->toBe([$report, $beach, $sunset])
        ->and($ids(['sort' => '-size']))->toBe([$sunset, $beach, $report])
        // Images without alt text in the primary language first, then with it, then files that need none.
        ->and($ids(['sort' => 'alt']))->toBe([$sunset, $beach, $report])
        ->and($ids(['sort' => '-alt']))->toBe([$report, $beach, $sunset])
        ->and($ids(['kinds' => ['image']]))->toBe([$beach, $sunset])
        ->and($ids(['kinds' => ['document']]))->toBe([$report])
        ->and($ids(['search' => 'SUNS']))->toBe([$sunset])
        ->and($ids(['search' => 'platja']))->toBe([$beach])
        ->and($ids(['ids' => [$sunset, $beach]]))->toBe([$sunset, $beach])
        ->and($ids(['limit' => 1, 'offset' => 1]))->toBe([$report])
        ->and(json(operation($paths, $session, 'assets.list', ['kinds' => ['font'], 'sort' => 'weight', 'limit' => 0]), 'errors'))
        ->toBe(['kinds' => 'invalid', 'sort' => 'invalid', 'limit' => 'invalid']);
});

it('sorts by alt text in the primary language only', function (): void {
    [$paths, $session] = mediaInstallation();
    operation($paths, $session, 'locales.update', ['locales' => [['code' => 'en', 'name' => 'English', 'status' => 'public'], ['code' => 'ca', 'name' => 'Català', 'status' => 'public']]]);
    $anchor = MediaFiles::asset($paths, $session, 'Anchor.png', MediaFiles::png(8, 8));
    $bay = MediaFiles::asset($paths, $session, 'Bay.png', MediaFiles::png(10, 8));
    $cove = MediaFiles::asset($paths, $session, 'Cove.png', MediaFiles::png(12, 8));
    $notes = MediaFiles::asset($paths, $session, 'Notes.pdf', "%PDF-1.4\n%%EOF\n");
    // Only in Catalan, with the English key written inside the text.
    operation($paths, $session, 'assets.update', ['id' => $anchor, 'alt' => ['ca' => 'Un text amb "en": a dins']]);
    operation($paths, $session, 'assets.update', ['id' => $bay, 'alt' => ['en' => 'A bay']]);
    $ids = static fn(string $sort): array => array_column((array) json(operation($paths, $session, 'assets.list', ['sort' => $sort]), 'assets'), 'id');

    expect($ids('alt'))->toBe([$anchor, $cove, $bay, $notes])
        ->and($ids('-alt'))->toBe([$notes, $bay, $anchor, $cove]);
});

it('leaves out media types a picker refuses, so counts stay true', function (): void {
    [$paths, $session] = mediaInstallation();
    MediaFiles::asset($paths, $session, 'photo.png', MediaFiles::png());
    MediaFiles::asset($paths, $session, 'icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8"><circle r="4"/></svg>');
    $list = static fn(mixed $excluded = []): Response => operation($paths, $session, 'assets.list', ['kinds' => ['image'], 'excludeTypes' => $excluded]);

    expect(json($list(), 'total'))->toBe(2)
        ->and(json($list(['image/svg+xml']), 'total'))->toBe(1)
        ->and(json($list(['image/svg+xml']), 'assets.0.name'))->toBe('photo.png')
        ->and(json($list(['text/html']), 'errors'))->toBe(['excludeTypes' => 'invalid'])
        ->and(json($list('image/svg+xml'), 'errors'))->toBe(['excludeTypes' => 'invalid']);
});

it('describes assets per language and moves their focal point', function (): void {
    [$paths, $session] = mediaInstallation();
    operation($paths, $session, 'locales.update', ['locales' => [['code' => 'ca', 'name' => 'Català', 'status' => 'public'], ['code' => 'en', 'name' => 'English', 'status' => 'public']]]);
    $id = MediaFiles::asset($paths, $session, 'photo.jpg', MediaFiles::jpeg(400, 300));
    request('GET', "/media/{$id}/r1/w160-1x1/photo.webp", $paths->root);
    $described = operation($paths, $session, 'assets.update', ['id' => $id, 'alt' => ['en' => ' A red and blue card ', 'ca' => 'Una targeta'], 'title' => ['ca' => 'Targeta']]);
    $partly = operation($paths, $session, 'assets.update', ['id' => $id, 'alt' => ['ca' => ''], 'focalPoint' => ['x' => 0.25, 'y' => 1]]);
    $invalid = operation($paths, $session, 'assets.update', ['id' => $id, 'alt' => ['fr' => 'Une carte', 'en' => str_repeat('a', 501)], 'focalPoint' => ['x' => 2, 'y' => 0], 'kind' => 'video']);

    expect(json($described, 'asset'))->toMatchArray([
        'alt' => ['ca' => 'Una targeta', 'en' => 'A red and blue card'],
        'title' => ['ca' => 'Targeta'],
        'url' => "media/{$id}/r1/photo.jpg",
    ])
        ->and(json($partly, 'asset'))->toMatchArray([
            'alt' => ['en' => 'A red and blue card'],
            'focalPoint' => ['x' => 0.25, 'y' => 1],
            'url' => "media/{$id}/r2/photo.jpg",
        ])
        // Crops made around the old focal point are gone, to be made again.
        ->and(is_dir($paths->media("{$id}/r1")))->toBeFalse()
        ->and(json($invalid, 'errors'))->toBe(['kind' => 'unknown', 'focalPoint' => 'invalid']);
});

it('replaces an asset\'s file and keeps its ID and texts', function (): void {
    [$paths, $session] = mediaInstallation();
    $id = MediaFiles::asset($paths, $session, 'old.jpg', MediaFiles::jpeg(200, 100));
    operation($paths, $session, 'assets.update', ['id' => $id, 'alt' => ['en' => 'Kept']]);
    request('GET', "/media/{$id}/r1/w160/old.webp", $paths->root);
    $replaced = operation($paths, $session, 'assets.replace', ['id' => $id, 'upload' => MediaFiles::upload($paths, $session, 'New one.png', MediaFiles::png(320, 320))]);
    $mismatch = operation($paths, $session, 'assets.replace', ['id' => $id, 'upload' => MediaFiles::upload($paths, $session, 'doc.pdf', "%PDF-1.4\n")]);

    expect(json($replaced, 'asset'))->toMatchArray([
        'id' => $id,
        'file' => 'new-one.png',
        'mime' => 'image/png',
        'width' => 320,
        'alt' => ['en' => 'Kept'],
        'url' => "media/{$id}/r2/new-one.png",
    ])
        ->and(is_file($paths->media("{$id}/r1/old.jpg")))->toBeFalse()
        ->and(is_dir($paths->media("{$id}/r1")))->toBeFalse()
        ->and(is_file($paths->media("{$id}/r2/new-one.png")))->toBeTrue()
        ->and(json($mismatch, 'errors'))->toBe(['upload' => 'kind_mismatch']);
});

it('keeps an asset\'s files and data when its change is undone before it is saved', function (string $operation): void {
    [$paths, $session] = mediaInstallation();
    $id = MediaFiles::asset($paths, $session, 'photo.jpg', MediaFiles::jpeg(400, 300));
    request('GET', "/media/{$id}/r1/w160/photo.webp", $paths->root);
    $original = file_get_contents($paths->media("{$id}/r1/photo.jpg"));
    $connection = testContainer($paths)->connection();
    $row = fn(): array => $connection->fetchAll('SELECT * FROM ' . $connection->table('assets') . ' WHERE id = :id', ['id' => $id]);
    $before = $row();
    $input = match ($operation) {
        'assets.update' => ['id' => $id, 'focalPoint' => ['x' => 0.25, 'y' => 1]],
        'assets.replace' => ['id' => $id, 'upload' => MediaFiles::upload($paths, $session, 'photo.jpg', MediaFiles::jpeg(200, 100))],
        default => ['id' => $id],
    };
    // A change is saved with its audit entry: without the log's table, saving fails and the change is undone.
    $connection->execute('DROP TABLE ' . $connection->table('operation_log'));
    $log = ini_set('error_log', '/dev/null');

    try {
        $failed = operation($paths, $session, $operation, $input);
    } finally {
        ini_set('error_log', (string) $log);
    }

    expect($failed->getStatusCode())->toBe(500)
        ->and($row())->toBe($before)
        ->and(file_get_contents($paths->media("{$id}/r1/photo.jpg")))->toBe($original)
        ->and(is_file($paths->media("{$id}/r1/w160/photo.webp")))->toBeTrue();
})->with(['assets.update', 'assets.replace', 'assets.delete']);

it('refuses a change of texts made from a revision a replacement took, so the new file stays', function (): void {
    [$paths, $session] = mediaInstallation();
    $id = MediaFiles::asset($paths, $session, 'photo.png', MediaFiles::png(100, 100));
    $container = testContainer($paths);
    $library = $container->assetLibrary();
    // The texts were read at the first revision, then a replacement saved the second.
    $read = $container->assets()->find($id) ?? throw new LogicException('The asset was not added.');
    $library->replace($read, $container->uploads()->fromContents(MediaFiles::png(320, 320), 'new.png', 'someone', PHP_INT_MAX), 'someone');
    $conflict = null;

    try {
        $library->update($read, ['en' => 'A late caption'], null, false, null, 'someone');
    } catch (OperationConflict $exception) {
        $conflict = $exception->reason;
    }

    $asset = $container->assets()->find($id);
    $kept = $library->update($asset, ['en' => 'A caption'], null, false, null, 'someone');
    $saved = $container->assets()->find($id);

    expect($conflict)->toBe('changed')
        ->and([$asset->revision, $asset->file, $asset->width, $asset->alt])->toBe([2, 'new.png', 320, []])
        ->and([$saved->revision, $saved->file, $saved->alt])->toBe([2, 'new.png', ['en' => 'A caption']])
        ->and($kept->alt)->toBe(['en' => 'A caption']);
});

it('refuses a replacement made from a revision another replacement took, so the file keeps its data', function (): void {
    [$paths, $session] = mediaInstallation();
    $id = MediaFiles::asset($paths, $session, 'photo.png', MediaFiles::png(100, 100));
    $container = testContainer($paths);
    $library = $container->assetLibrary();
    $upload = static fn(string $bytes): Upload => $container->uploads()->fromContents($bytes, 'new.png', 'someone', PHP_INT_MAX);
    // Both replacements read the asset at its first revision, and their files have the same name.
    $read = $container->assets()->find($id) ?? throw new LogicException('The asset was not added.');
    $library->replace($read, $upload(MediaFiles::png(320, 320)), 'someone');
    $second = $upload(MediaFiles::png(200, 120));
    $conflict = null;

    try {
        $library->replace($read, $second, 'someone');
    } catch (OperationConflict $exception) {
        $conflict = $exception->reason;
    }

    $asset = $container->assets()->find($id);
    $stored = getimagesize($paths->media("{$id}/r2/new.png"));

    expect($conflict)->toBe('changed')
        ->and([$asset->revision, $asset->width, $asset->height])->toBe([2, 320, 320])
        ->and($stored === false ? null : [$stored[0], $stored[1]])->toBe([320, 320])
        // The refused upload stays, for the client to try again.
        ->and(is_file($container->uploads()->path($second)))->toBeTrue();
});

it('lets editors and roles with media.manage change the library, and others only read it', function (): void {
    [$paths, $admin] = mediaInstallation();
    $id = MediaFiles::asset($paths, $admin, 'a.png', MediaFiles::png());
    createUser($paths, Role::Editor, 'editor@example.com');
    $editor = signIn($paths, 'editor@example.com');
    $reader = mediaRoleSession($paths, $admin, ['content.manage'], 'reader@example.com');
    $uploader = mediaRoleSession($paths, $admin, ['content.manage', 'media.manage'], 'uploader@example.com');
    $tokens = static fn(bool $readOnly): string => jsonText(operation($paths, $admin, 'tokens.create', ['name' => 'Agent', 'role' => 'admin', 'readOnly' => $readOnly]), 'secret');
    $readOnly = $tokens(true);
    $start = static fn(string $as): Response => MediaFiles::send($paths, $as, 'POST', '/api/admin/uploads', json: ['name' => 'a.txt', 'size' => 3]);

    expect(MediaFiles::create($paths, $editor, 'b.png', MediaFiles::png(10, 10))->getStatusCode())->toBe(200)
        ->and(MediaFiles::create($paths, $uploader, 'c.png', MediaFiles::png(12, 12))->getStatusCode())->toBe(200)
        ->and(MediaFiles::create($paths, $tokens(false), 'd.png', MediaFiles::png(14, 14))->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $reader, 'assets.list'), 'total'))->toBe(4)
        ->and(operation($paths, $reader, 'assets.get', ['id' => $id])->getStatusCode())->toBe(200)
        ->and(json(operation($paths, $reader, 'assets.update', ['id' => $id, 'alt' => ['en' => 'x']]), 'reason'))->toBe('forbidden')
        ->and(json(operation($paths, $reader, 'assets.delete', ['id' => $id]), 'reason'))->toBe('forbidden')
        ->and($start($reader)->getStatusCode())->toBe(403)
        ->and(json($start($reader), 'reason'))->toBe('forbidden')
        ->and(json($start($readOnly), 'reason'))->toBe('read_only')
        ->and(MediaFiles::send($paths, 'cr_unknown', 'POST', '/api/admin/uploads', json: ['name' => 'a.txt', 'size' => 3])->getStatusCode())->toBe(401);
});

it('logs changes to the library, never the chunks', function (): void {
    [$paths, $session] = mediaInstallation();
    $id = MediaFiles::asset($paths, $session, 'a.png', MediaFiles::png());
    operation($paths, $session, 'assets.delete', ['id' => $id]);
    $entries = array_column((array) json(operation($paths, $session, 'operations.list'), 'entries'), 'operation');

    expect(array_values(array_filter($entries, static fn(mixed $name): bool => $name !== 'auth.sign_in')))->toBe(['assets.delete', 'assets.create']);
});
