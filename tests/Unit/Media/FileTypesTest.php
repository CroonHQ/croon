<?php

declare(strict_types=1);

use Croon\Media\AssetKind;
use Croon\Media\FileType;
use Croon\Media\FileTypes;
use Croon\Tests\Support\MediaFiles;

/**
 * The type `FileTypes` detects for `$bytes` uploaded as `$name`.
 */
function detectedType(string $bytes, string $name = 'upload'): ?FileType
{
    $path = (string) tempnam(sys_get_temp_dir(), 'type');
    file_put_contents($path, $bytes);

    try {
        return (new FileTypes())->detect($path, $name);
    } finally {
        unlink($path);
    }
}

it('detects SVG as an image, whatever it holds, since it is sanitized before it is stored', function (string $svg): void {
    expect(detectedType($svg, 'icon.png'))->toEqual(new FileType('image/svg+xml', 'svg', AssetKind::Image));
})->with([
    'a plain icon' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M0 0h24v24H0z"/></svg>'],
    'a declaration, a comment, and a byte order mark' => ["\xEF\xBB\xBF<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- Generator: an editor -->\n<svg xmlns=\"http://www.w3.org/2000/svg\"/>"],
    'a script' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    'a document type without an internal subset' => ['<?xml version="1.0"?><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd"><svg xmlns="http://www.w3.org/2000/svg"/>'],
]);

it('refuses SVG with an internal subset, and markup that is not SVG', function (string $bytes): void {
    expect(detectedType($bytes, 'icon.svg'))->toBeNull();
})->with([
    'an internal subset' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [<!ENTITY x "y">]><svg xmlns="http://www.w3.org/2000/svg"/>'],
    'entities' => ['<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg/>'],
    'HTML' => ['<html><body><svg/></body></html>'],
    'text before the root' => ["Hello\n<svg xmlns=\"http://www.w3.org/2000/svg\"/>"],
    'a compressed SVG' => [(string) gzencode('<svg xmlns="http://www.w3.org/2000/svg"/>')],
]);

it('detects Office files with and without macros, by their parts and content types', function (array $entries, string $mime, string $extension): void {
    expect(detectedType(MediaFiles::zip($entries)))->toEqual(new FileType($mime, $extension, AssetKind::Document));
})->with([
    'docx' => [['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>'], 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx'],
    'docm' => [['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>', 'word/vbaProject.bin' => 'VBA'], 'application/vnd.ms-word.document.macroEnabled.12', 'docm'],
    'xlsm' => [['[Content_Types].xml' => '<Types/>', 'xl/workbook.xml' => '<workbook/>', 'xl/vbaProject.bin' => 'VBA'], 'application/vnd.ms-excel.sheet.macroEnabled.12', 'xlsm'],
    'pptm' => [['[Content_Types].xml' => '<Types/>', 'ppt/presentation.xml' => '<p:presentation/>', 'ppt/vbaProject.bin' => 'VBA'], 'application/vnd.ms-powerpoint.presentation.macroEnabled.12', 'pptm'],
    'xlsm saved without macros' => [
        ['[Content_Types].xml' => '<Types><Override PartName="/xl/workbook.xml" ContentType="application/vnd.ms-excel.sheet.macroEnabled.main+xml"/></Types>', 'xl/workbook.xml' => '<workbook/>'],
        'application/vnd.ms-excel.sheet.macroEnabled.12',
        'xlsm',
    ],
    'OpenDocument with scripts' => [['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet', 'content.xml' => '<c/>', 'Basic/Standard/Module1.xml' => '<m/>', 'Scripts/python/run.py' => 'print(1)'], 'application/vnd.oasis.opendocument.spreadsheet', 'ods'],
    'another archive' => [['photos/a.jpg' => 'jpeg', 'notes.txt' => 'Hello'], 'application/zip', 'zip'],
    'another OpenDocument type' => [['mimetype' => 'application/vnd.oasis.opendocument.graphics', 'content.xml' => '<c/>'], 'application/zip', 'zip'],
])->skip(! class_exists(ZipArchive::class), 'Needs the zip extension to make the archives.');

it('accepts a file of no known type as just a file, with its extension', function (string $name, string $bytes, string $extension): void {
    expect(detectedType($bytes, $name))->toEqual(new FileType('application/octet-stream', $extension, AssetKind::File));
})->with([
    'a 3D model' => ['Chair.GLB', "glTF\x02\0\0\0" . str_repeat("\0", 32), 'glb'],
    'a program' => ['setup.exe', "MZ\x90\x00\x03" . str_repeat("\0", 64), 'exe'],
    'JSON' => ['data.json', '{"a": 1}', 'json'],
    'Markdown that holds markup' => ['readme.md', "# Hi\n\n<script>alert(1)</script>\n", 'md'],
    'a QuickTime video, which is not MP4' => ['clip.mov', "\0\0\0\x14ftypqt  \0\0\0\0qt  ", 'mov'],
    'an e-book, a ZIP of its own kind' => ['book.epub', fn(): string => MediaFiles::zip(['mimetype' => 'application/epub+zip', 'book.opf' => '<package/>']), 'epub'],
])->skip(! class_exists(ZipArchive::class), 'Needs the zip extension to make the archives.');

it('accepts web pages, XML, and JavaScript as just files', function (string $extension): void {
    expect(detectedType("<html><script>alert(1)</script></html>\n", "x.{$extension}"))->toEqual(new FileType('application/octet-stream', $extension, AssetKind::File))
        ->and(FileTypes::isWeb($extension))->toBeTrue();
})->with(['html', 'htm', 'xhtml', 'xht', 'mhtml', 'mht', 'hta', 'htc', 'xml', 'xsl', 'xslt', 'js', 'mjs', 'cjs', 'svgz']);

it('keeps every extension the web server denies in media/ out of addresses', function (): void {
    $rules = (string) file_get_contents(dirname(__DIR__, 3) . '/media/.htaccess');
    expect(preg_match('/<FilesMatch "\(\?i\)(.+)">\s+Require all denied/', $rules, $match))->toBe(1);
    $denied = array_filter(
        ['php', 'php7', 'phtml', 'phar', 'pl', 'py', 'cgi', 'sh', 'shtml', 'htaccess', 'htm', 'html', 'svgz', 'xml', 'js', 'md', 'glb'],
        static fn(string $extension): bool => preg_match('/' . ($match[1] ?? '') . '/', "x.{$extension}") === 1,
    );

    expect($denied)->toHaveCount(14)
        ->and(array_filter($denied, static fn(string $extension): bool => ! FileTypes::refuses($extension) && ! FileTypes::isWeb($extension)))->toBe([]);
});

it('refuses what a server could run, by its extension', function (string $name): void {
    expect(detectedType("\x01\x02\x03binary", $name))->toBeNull()
        ->and(detectedType("plain text\n", $name))->toBeNull();
})->with([
    'x.php', 'x.PHP8', 'x.php83', 'x.phps', 'x.phtml', 'x.phar', 'x.pht', 'x.shtml',
    'x.py', 'x.pl', 'x.cgi', 'x.sh', 'x.aspx', 'x.jsp', '.htaccess', '.user.ini',
]);

it('refuses files named as a known type that are not one, and binaries without an extension', function (string $name): void {
    expect(detectedType("\x01\x02\x03binary", $name))->toBeNull();
})->with(['photo.jpg', 'photo.JPEG', 'clip.mp4', 'guide.pdf', 'notes.txt', 'talk.vtt', 'unnamed', 'odd.extension-with-dashes', 'x.seventeencharacter']);

it('refuses a script by its first line, whatever its extension', function (): void {
    expect(detectedType("#!/bin/sh\nls\n", 'run.tool'))->toBeNull();
});

it('detects captions by their extension and content', function (string $name, string $bytes, ?FileType $type): void {
    expect(detectedType($bytes, $name))->toEqual($type);
})->with([
    'WebVTT' => ['talk.vtt', "WEBVTT\n\n00:00.000 --> 00:02.000\n<v Ada>Hello</v>\n", new FileType('text/vtt', 'vtt', AssetKind::Document)],
    'WebVTT with a byte order mark' => ['talk.VTT', "\xEF\xBB\xBFWEBVTT - Talk\n", new FileType('text/vtt', 'vtt', AssetKind::Document)],
    'text named WebVTT' => ['talk.vtt', "Hello\n", null],
    'WebVTT with markup' => ['talk.vtt', "WEBVTT\n\n<script>alert(1)</script>\n", null],
    'SubRip' => ['talk.srt', "1\r\n00:00:00,000 --> 00:00:02,000\r\nHello\r\n", new FileType('application/x-subrip', 'srt', AssetKind::Document)],
    'text named SubRip' => ['talk.srt', "Hello\n", null],
]);

it('lists extensions as stored names have them', function (): void {
    expect(FileTypes::extensions(['.VTT', 'jpeg', 'jpg', ' srt ']))->toBe(['vtt', 'jpg', 'srt'])
        ->and(FileTypes::extensions([]))->toBe([])
        ->and(FileTypes::extensions('vtt'))->toBeNull()
        ->and(FileTypes::extensions(['']))->toBeNull()
        ->and(FileTypes::extensions(['tar.gz']))->toBeNull()
        ->and(FileTypes::extensions(array_map(static fn(int $n): string => "e{$n}", range(1, 51))))->toBeNull();
});

it('gives a kind to every extension of a known type', function (): void {
    foreach (FileTypes::EXTENSIONS as $extension => $kind) {
        expect(FileTypes::refuses($extension))->toBeFalse()
            ->and($kind)->not->toBe(AssetKind::File);
    }
});

it('refuses files that only start like a ZIP archive', function (): void {
    expect(detectedType("PK\x03\x04" . str_repeat("\0", 64)))->toBeNull()
        ->and(detectedType("PK\x03\x04<html><script>alert(1)</script></html>"))->toBeNull();
});

/**
 * An Excel workbook whose `[Content_Types].xml` says it is macro-enabled
 * but holds `$padding` first, stored or deflated, and no VBA project.
 */
function workbookWithContentTypes(string $padding, bool $stored): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'zip');
    $archive = new ZipArchive();
    $archive->open($path, ZipArchive::OVERWRITE);
    $archive->addFromString('[Content_Types].xml', $padding . '<Types><Override ContentType="application/vnd.ms-excel.sheet.macroEnabled.main+xml"/></Types>');
    $archive->setCompressionName('[Content_Types].xml', $stored ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE);
    $archive->addFromString('xl/workbook.xml', '<workbook/>');
    $archive->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

it('reads a content types part it can bound, and otherwise falls back to the VBA project alone', function (string $bytes, string $extension): void {
    expect(detectedType($bytes)?->extension)->toBe($extension);
})->with([
    'small and deflated' => [fn(): string => workbookWithContentTypes('', false), 'xlsm'],
    'stored larger than it reads' => [fn(): string => workbookWithContentTypes(str_repeat('<!-- padding -->', 70_000), true), 'xlsx'],
    'deflated small, inflating past what it reads' => [fn(): string => workbookWithContentTypes(str_repeat(' ', 2_000_000), false), 'xlsx'],
    'its local header at a wrong offset' => [function (): string {
        $bytes = workbookWithContentTypes('', false);
        $record = strpos($bytes, "PK\x01\x02");

        // The directory's record for the first entry, `[Content_Types].xml`, now points into the middle of the file.
        return substr_replace($bytes, pack('V', 7), (int) $record + 42, 4);
    }, 'xlsx'],
    'its local header past the end' => [function (): string {
        $bytes = workbookWithContentTypes('', false);

        return substr_replace($bytes, pack('V', 0x7FFFFFF0), (int) strpos($bytes, "PK\x01\x02") + 42, 4);
    }, 'xlsx'],
])->skip(! class_exists(ZipArchive::class), 'Needs the zip extension to make the archives.');
