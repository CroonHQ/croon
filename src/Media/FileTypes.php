<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Support\Lists;

/**
 * Tells which accepted type a file is from its content, not from the name or
 * the media type the client sends, which anyone can fake; the name counts
 * only where the content does not settle it. Known types are images (JPEG,
 * PNG, GIF, WebP, AVIF when the server can process it, and SVG), PDF, plain
 * text and CSV, Word, Excel, and PowerPoint files (`docx`, `xlsx`, `pptx`,
 * told apart by the parts their ZIP directory lists, and `docm`, `xlsm`,
 * `pptm` when they hold macros), OpenDocument text, spreadsheets, and
 * presentations (by the media type they store first, with or without
 * scripts), other ZIP archives, captions (WebVTT and SubRip), audio (MP3,
 * M4A, Ogg), and video (MP4, WebM). Any other file is accepted as just a
 * file (`AssetKind::File`): it keeps the extension of its uploaded name,
 * and is served only as a download, by Croon itself, from a file that
 * never has that extension (`MediaFiles`), so web pages, XML, and
 * JavaScript are taken too (`WEB`). Refused are the extensions a server
 * could run (`REFUSED`), files named as a known type that are not one, and
 * files without an extension nor a known type.
 *
 * Documents and archives are only ever downloaded, never opened in the
 * site's origin nor extracted, so the macros and scripts they may hold run,
 * if at all, where the person who downloads them chooses. An SVG is a
 * document that may run scripts when opened directly: it is accepted as an
 * image, and `SvgSanitizer` rewrites it from an allow-list before it is
 * stored. Images and text that also hold markup or PHP code (a polyglot,
 * which a careless server or browser could run as a page or a script) are
 * refused: all of a text, and the parts of an image other than its
 * compressed pixels (`ImageStructure`), which look random and would match
 * by chance. Text of another extension may hold markup (Markdown does): it
 * is just a file.
 *
 * That check is best effort: markup hidden in pixel data, or past what a
 * trailer's scan reads, goes unseen. The protection that counts is the web
 * server's: nothing in `media/` runs, every stored file gets the extension
 * of its detected type, browsers may not guess another type (`nosniff`),
 * and documents and archives are downloaded; the installer checks the
 * first two from the browser. For SVG, the sanitizer is what counts, and
 * the policy the server may send with it a second layer.
 *
 * Plain text, CSV, and captions look alike, and a ZIP archive may be a
 * format of its own (an e-book, a 3D model), so there the uploaded name's
 * extension counts too, as it does for a file of no known type.
 */
final readonly class FileTypes
{
    /** Every media type the library stores files as. */
    public const array MEDIA_TYPES = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif', SvgSanitizer::MIME,
        'video/mp4', 'video/webm', 'audio/mpeg', 'audio/mp4', 'audio/ogg',
        'application/pdf', 'text/plain', 'text/csv', 'application/zip',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/vnd.ms-word.document.macroEnabled.12',
        'application/vnd.ms-excel.sheet.macroEnabled.12',
        'application/vnd.ms-powerpoint.presentation.macroEnabled.12',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/vnd.oasis.opendocument.presentation',
        ...self::CAPTIONS, self::ANY,
    ];

    /** Captions, by extension: text a site's `<track>` reads, never a download. */
    public const array CAPTIONS = ['vtt' => 'text/vtt', 'srt' => 'application/x-subrip'];

    /** The media type of a file of no known type. */
    public const string ANY = 'application/octet-stream';

    /** What a file name's extension may be, without its dot. */
    public const string EXTENSION = '/^[a-z0-9]{1,16}$/D';

    /** The most extensions a list of them has. */
    private const int MAX_EXTENSIONS = 50;

    /** Extensions written in more than one way, as stored names have them. */
    public const array ALIASES = ['jpeg' => 'jpg', 'm4v' => 'mp4', 'm4b' => 'm4a', 'oga' => 'ogg'];

    /** The extensions stored names of known types have, and the kind of each. */
    public const array EXTENSIONS = [
        'jpg' => AssetKind::Image, 'png' => AssetKind::Image, 'gif' => AssetKind::Image,
        'webp' => AssetKind::Image, 'avif' => AssetKind::Image, 'svg' => AssetKind::Image,
        'mp4' => AssetKind::Video, 'webm' => AssetKind::Video,
        'mp3' => AssetKind::Audio, 'm4a' => AssetKind::Audio, 'ogg' => AssetKind::Audio,
        'pdf' => AssetKind::Document, 'txt' => AssetKind::Document, 'csv' => AssetKind::Document,
        'vtt' => AssetKind::Document, 'srt' => AssetKind::Document, 'zip' => AssetKind::Document,
        'docx' => AssetKind::Document, 'xlsx' => AssetKind::Document, 'pptx' => AssetKind::Document,
        'docm' => AssetKind::Document, 'xlsm' => AssetKind::Document, 'pptm' => AssetKind::Document,
        'odt' => AssetKind::Document, 'ods' => AssetKind::Document, 'odp' => AssetKind::Document,
    ];

    /** Extensions a server could run, should one ever run what Croon keeps as `file.bin`, or read as its settings. */
    private const string REFUSED = '/^(?:php[0-9]*|phps|phtml|pht|phar|shtml?|stm|py|pyc|pl|cgi|fcgi|sh|bash|rb|lua'
        . '|aspx?|ashx|asmx|jspx?|cfm|htaccess|htpasswd)$/D';

    /**
     * Extensions a browser could open as a page or run as a script. The
     * web server's rules for `media/` refuse some of their addresses, which
     * would never reach Croon, so theirs end otherwise (`Asset::path()`).
     */
    private const string WEB = '/^(?:x?html?|xht|mht|mhtml|hta|htc|xml|xslt?|svgz|[cm]?js)$/D';

    /** Office Open XML files, by a part only that format has: without macros, and with them. */
    private const array OFFICE = [
        'word/document.xml' => [
            ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'docx'],
            ['application/vnd.ms-word.document.macroEnabled.12', 'docm'],
        ],
        'xl/workbook.xml' => [
            ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlsx'],
            ['application/vnd.ms-excel.sheet.macroEnabled.12', 'xlsm'],
        ],
        'ppt/presentation.xml' => [
            ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'pptx'],
            ['application/vnd.ms-powerpoint.presentation.macroEnabled.12', 'pptm'],
        ],
    ];

    /** The part an Office file keeps its macros in. */
    private const string MACROS = 'vbaProject.bin';

    /** Largest `[Content_Types].xml` read, compressed and not, in bytes. */
    private const int CONTENT_TYPES = 1_048_576;

    /** OpenDocument files, by the `mimetype` entry they start with. */
    private const array OPEN_DOCUMENT = [
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
        'application/vnd.oasis.opendocument.presentation' => 'odp',
    ];

    /** Brands of ISO media files (`ftyp`) that are MP4 video. */
    private const array MP4_BRANDS = ['isom', 'iso2', 'iso4', 'iso5', 'iso6', 'mp41', 'mp42', 'avc1', 'dash', 'M4V ', 'MSNV', 'mmp4'];

    /**
     * Markup and code that have no place in images or text: PHP's open
     * tags, HTML elements that run or embed content, and XML documents
     * (SVG among them). XMP metadata (`<?xpacket`) is not markup of this kind.
     */
    private const string MARKUP = '/<\?(?:php|=|\s|xml\b)|<(?:script|html|body|svg|iframe|object|embed|!doctype)\b/i';

    /**
     * An SVG's start: an optional byte order mark, XML declaration,
     * comments, and document type, then its root. A document type with an
     * internal subset, where entities are declared, is not allowed, so such
     * a file is text with markup, and refused.
     */
    private const string SVG = '/^(?:\xEF\xBB\xBF)?\s*(?:<\?xml\s[^>]*\?>\s*)?(?:<!--(?:(?!-->).)*-->\s*|<!DOCTYPE[^>\[]*>\s*)*<svg[\s>\/]/s';

    /** Size of the blocks read to scan a file, in bytes. */
    private const int BLOCK = 1_048_576;

    /** How much of a file's end is read to find the names of a ZIP archive's entries. */
    private const int ZIP_DIRECTORY = 262_144;

    /**
     * @param  bool  $avif  whether AVIF images are accepted: only when the server can process them
     */
    public function __construct(private bool $avif = false) {}

    /**
     * The type of the file at `$path`, or null when it is not one the
     * library accepts.
     *
     * @param  string  $name  the uploaded name, whose extension counts for text, ZIP archives, and files of no known type
     *
     * @throws UnreadableFile when an image's structure cannot be read
     */
    public function detect(string $path, string $name): ?FileType
    {
        $head = self::read($path, 0, 4096);

        if ($head === '') {
            return null;
        }

        $type = $this->image($path, $head)
            ?? self::media($head)
            ?? self::document($path, $head)
            ?? self::svg($path, $head);

        if ($type === null || $type->mime === 'application/zip') {
            $type = self::byName($path, $head, $name, $type);
        }

        // Images and text are what a careless browser might take for a page; an SVG is sanitized instead.
        $markup = match (true) {
            $type === null, $type->mime === SvgSanitizer::MIME => false,
            $type->isImage() => preg_match(self::MARKUP, (new ImageStructure())->keptBytes($path, $type->mime)) === 1,
            str_starts_with($type->mime, 'text/'), in_array($type->mime, self::CAPTIONS, true) => self::holdsMarkup($path),
            default => false,
        };

        return $markup ? null : $type;
    }

    private function image(string $path, string $head): ?FileType
    {
        $type = match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => new FileType('image/jpeg', 'jpg', AssetKind::Image),
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => new FileType('image/png', 'png', AssetKind::Image),
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => new FileType('image/gif', 'gif', AssetKind::Image),
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => new FileType('image/webp', 'webp', AssetKind::Image),
            $this->avif && substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), ['avif', 'avis'], true) => new FileType('image/avif', 'avif', AssetKind::Image),
            default => null,
        };

        if ($type === null) {
            return null;
        }

        // An image by its signature must also read as one, with a size: otherwise it is damaged.
        $size = @getimagesize($path);

        if (! is_array($size) || $size[0] < 1 || $size[1] < 1 || $size['mime'] !== $type->mime) {
            throw new UnreadableFile('The image cannot be read.');
        }

        return $type;
    }

    private static function media(string $head): ?FileType
    {
        if (substr($head, 4, 4) === 'ftyp') {
            $brand = substr($head, 8, 4);

            return match (true) {
                in_array($brand, ['M4A ', 'M4B '], true) => new FileType('audio/mp4', 'm4a', AssetKind::Audio),
                in_array($brand, self::MP4_BRANDS, true) => new FileType('video/mp4', 'mp4', AssetKind::Video),
                default => null,
            };
        }

        if (str_starts_with($head, "\x1A\x45\xDF\xA3")) {
            return str_contains(substr($head, 0, 64), 'webm') ? new FileType('video/webm', 'webm', AssetKind::Video) : null;
        }

        if (str_starts_with($head, 'OggS')) {
            return new FileType('audio/ogg', 'ogg', AssetKind::Audio);
        }

        // An ID3 tag, or the frame header of an MPEG audio layer III frame.
        $second = ord($head[1] ?? "\0");

        if (str_starts_with($head, 'ID3') || ($head[0] === "\xFF" && ($second & 0xE0) === 0xE0 && ($second & 0x06) === 0x02)) {
            return new FileType('audio/mpeg', 'mp3', AssetKind::Audio);
        }

        return null;
    }

    private static function document(string $path, string $head): ?FileType
    {
        if (str_starts_with($head, '%PDF-')) {
            return new FileType('application/pdf', 'pdf', AssetKind::Document);
        }

        if (! str_starts_with($head, "PK\x03\x04")) {
            return null;
        }

        // Entry names are listed, uncompressed, in the directory at the end, which ends with its own record.
        $size = filesize($path) ?: 0;
        $directory = self::read($path, max(0, $size - self::ZIP_DIRECTORY), self::ZIP_DIRECTORY);

        if (! str_contains($directory, "PK\x05\x06")) {
            return null;
        }

        // OpenDocument files store their media type first, uncompressed.
        if (substr($head, 30, 8) === 'mimetype') {
            $mime = rtrim(substr($head, 38, 60), "\0");

            foreach (self::OPEN_DOCUMENT as $type => $extension) {
                if (str_starts_with($mime, $type) && ! str_starts_with(substr($mime, strlen($type)), '-')) {
                    return new FileType($type, $extension, AssetKind::Document);
                }
            }
        }

        if (str_contains($directory, '[Content_Types].xml')) {
            foreach (self::OFFICE as $part => $types) {
                if (str_contains($directory, $part)) {
                    [$mime, $extension] = $types[self::holdsMacros($path, $directory) ? 1 : 0];

                    return new FileType($mime, $extension, AssetKind::Document);
                }
            }
        }

        return new FileType('application/zip', 'zip', AssetKind::Document);
    }

    /**
     * Whether an Office file is macro-enabled: it has a VBA project, or its
     * `[Content_Types].xml` says so (a macro-enabled file saved without
     * macros still is one, and Office opens it only by that extension).
     */
    private static function holdsMacros(string $path, string $directory): bool
    {
        if (str_contains($directory, self::MACROS)) {
            return true;
        }

        $types = self::entry($path, $directory, '[Content_Types].xml');

        return $types !== null && stripos($types, 'macroEnabled') !== false;
    }

    /**
     * The content of a ZIP entry named in `$directory`, stored or deflated,
     * up to `CONTENT_TYPES` bytes; null when it cannot be read that way.
     */
    private static function entry(string $path, string $directory, string $name): ?string
    {
        try {
            // The directory's record of each entry: 46 bytes from its signature, then its name.
            for ($at = strpos($directory, "PK\x01\x02"); $at !== false; $at = strpos($directory, "PK\x01\x02", $at + 4)) {
                if (substr($directory, $at + 46, Bytes::uint16($directory, $at + 28, true)) !== $name) {
                    continue;
                }

                $compressed = Bytes::uint32($directory, $at + 20, true);
                $offset = Bytes::uint32($directory, $at + 42, true);
                $local = self::read($path, $offset, 30);

                if ($compressed > self::CONTENT_TYPES || Bytes::uint32($local, 0, true) !== 0x04034B50) {
                    return null;
                }

                $data = self::read($path, $offset + 30 + Bytes::uint16($local, 26, true) + Bytes::uint16($local, 28, true), $compressed);

                return match (Bytes::uint16($directory, $at + 10, true)) {
                    0 => $data,
                    8 => self::inflate($data),
                    default => null,
                };
            }
        } catch (UnreadableFile) {
            return null;
        }

        return null;
    }

    /**
     * Deflated data inflated a kilobyte at a time, so a small entry that
     * would grow past `CONTENT_TYPES` is given up as soon as it does; null
     * then, for damaged data, and without zlib (nearly always there, yet
     * not required: the VBA project alone tells then).
     */
    private static function inflate(string $data): ?string
    {
        $context = function_exists('inflate_init') ? inflate_init(ZLIB_ENCODING_RAW) : false;

        if ($context === false) {
            return null;
        }

        $inflated = '';
        // Damaged data is a warning to zlib and a refusal here.
        set_error_handler(static fn(): bool => true);

        try {
            foreach (str_split($data, 1024) as $chunk) {
                $part = inflate_add($context, $chunk);

                if ($part === false || strlen($inflated .= $part) > self::CONTENT_TYPES) {
                    return null;
                }
            }
        } finally {
            restore_error_handler();
        }

        return $inflated;
    }

    /**
     * An SVG, sanitized before it is stored; one larger than the
     * sanitizer reads, or not UTF-8 text, is not accepted.
     */
    private static function svg(string $path, string $head): ?FileType
    {
        if (preg_match(self::SVG, $head) !== 1 || (filesize($path) ?: 0) > SvgSanitizer::MAX_BYTES || ! self::isText($path)) {
            return null;
        }

        return new FileType(SvgSanitizer::MIME, 'svg', AssetKind::Image);
    }

    /**
     * Whether files with this extension (lower case, without its dot) are
     * never accepted, whatever they hold.
     */
    public static function refuses(string $extension): bool
    {
        return preg_match(self::REFUSED, $extension) === 1;
    }

    /**
     * Whether an address with this extension (lower case, without its dot)
     * could be taken for a page or a script, or refused as one.
     */
    public static function isWeb(string $extension): bool
    {
        return preg_match(self::WEB, $extension) === 1;
    }

    /**
     * Extensions as stored names have them, from a list as people write
     * them (`.VTT`, `jpeg`), each once; null when it is not a list of
     * extensions, or longer than `MAX_EXTENSIONS`.
     *
     * @return list<string>|null
     */
    public static function extensions(mixed $value): ?array
    {
        $extensions = [];

        foreach (Lists::uniqueStrings($value) ?? [''] as $item) {
            $extension = strtolower(ltrim(trim($item), '.'));

            if (preg_match(self::EXTENSION, $extension) !== 1) {
                return null;
            }

            $extensions[] = self::ALIASES[$extension] ?? $extension;
        }

        return count($extensions) > self::MAX_EXTENSIONS ? null : array_values(array_unique($extensions));
    }

    /**
     * The type of a file its content does not settle: text, a ZIP archive
     * (`$zip`), or of no known type, told by the extension of its uploaded
     * name.
     */
    private static function byName(string $path, string $head, string $name, ?FileType $zip): ?FileType
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $known = $extension === '' || isset(self::EXTENSIONS[self::ALIASES[$extension] ?? $extension]);

        // A script, by its name or its first line.
        if (self::refuses($extension) || strtolower($name) === '.user.ini' || str_starts_with($head, '#!')) {
            return null;
        }

        if (! $known && preg_match(self::EXTENSION, $extension) === 1) {
            return new FileType(self::ANY, $extension, AssetKind::File);
        }

        return $zip ?? self::text($path, $head, $extension);
    }

    /**
     * UTF-8 text without control characters, of the type its extension says
     * when its content may be that; plain text otherwise.
     */
    private static function text(string $path, string $head, string $extension): ?FileType
    {
        if (! self::isText($path)) {
            return null;
        }

        return match (true) {
            $extension === 'csv' => new FileType('text/csv', 'csv', AssetKind::Document),
            $extension === 'vtt' => preg_match('/^(?:\xEF\xBB\xBF)?WEBVTT(?:\s|$)/', $head) === 1 ? new FileType(self::CAPTIONS['vtt'], 'vtt', AssetKind::Document) : null,
            $extension === 'srt' => preg_match('/^(?:\xEF\xBB\xBF)?\s*\d+\s*\R\d{1,2}:\d{2}:\d{2}[,.]\d{1,3}\s*-->/', $head) === 1 ? new FileType(self::CAPTIONS['srt'], 'srt', AssetKind::Document) : null,
            default => new FileType('text/plain', 'txt', AssetKind::Document),
        };
    }

    private static function isText(string $path): bool
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $carry = '';

        try {
            while (! feof($handle)) {
                $block = fread($handle, self::BLOCK);

                if ($block === false) {
                    return false;
                }

                $data = $carry . $block;
                $carry = '';

                // A character may be split between two blocks: keep its first bytes for the next one.
                if (! feof($handle)) {
                    for ($cut = 0; $cut < 4 && ! mb_check_encoding(substr($data, 0, strlen($data) - $cut), 'UTF-8'); $cut++);

                    if ($cut === 4) {
                        return false;
                    }

                    $carry = $cut > 0 ? substr($data, -$cut) : '';
                    $data = substr($data, 0, strlen($data) - $cut);
                } elseif (! mb_check_encoding($data, 'UTF-8')) {
                    return false;
                }

                if (preg_match('/[\x00-\x08\x0B\x0E-\x1F\x7F]/', $data) === 1) {
                    return false;
                }
            }
        } finally {
            fclose($handle);
        }

        return $carry === '';
    }

    /**
     * Whether markup appears anywhere in the file, read block by block with
     * an overlap, so a tag split between two blocks is still found.
     */
    private static function holdsMarkup(string $path): bool
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return true;
        }

        $tail = '';

        try {
            while (! feof($handle)) {
                $block = fread($handle, self::BLOCK);

                if ($block === false) {
                    return true;
                }

                if (preg_match(self::MARKUP, $tail . $block) === 1) {
                    return true;
                }

                $tail = substr($block, -16);
            }
        } finally {
            fclose($handle);
        }

        return false;
    }

    private static function read(string $path, int $offset, int $length): string
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        try {
            fseek($handle, $offset);
            $bytes = fread($handle, max(1, $length));
        } finally {
            fclose($handle);
        }

        return $bytes === false ? '' : $bytes;
    }
}
