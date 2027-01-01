<?php

declare(strict_types=1);

namespace Croon\Media;

use JsonException;
use UnexpectedValueException;

/**
 * A file of the media library. Its original lives at
 * `media/{id}/r{revision}/{file}`, where `file` is a safe name made from
 * the uploaded one (`name`) with the extension of its detected type (a
 * file of no known type lives under another name: see `MediaFiles`);
 * derived images sit beside it. Width and height are those of an image shown the right way up
 * (after its EXIF `orientation`). Alt text and title are kept per language.
 * `revision` grows whenever the file or its focal point changes: it is
 * part of every path, so addresses change too and caches never show an
 * old file or crop. `folderId` is the virtual folder it is filed in (null
 * for the library's root), which never touches its files or URLs. `copy`
 * is the reduced working copy of an image too large for the server to
 * process, from which its derived sizes are made (`WorkingCopies`).
 * `placeholder` is the tiny version of an image that sites show while it
 * loads, as a data URI (`Placeholders`).
 * `sample` marks a sample file: an image drawn for sample records, or a
 * file uploaded to try a site with, which removing samples takes once
 * nothing uses it.
 */
final readonly class Asset
{
    /**
     * @param  array<string, string>  $alt  by language code
     * @param  array<string, string>  $title  by language code
     */
    public function __construct(
        public string $id,
        public AssetKind $kind,
        public string $mime,
        public int $size,
        public string $name,
        public string $file,
        public ?int $width,
        public ?int $height,
        public int $orientation,
        public string $hash,
        public ?FocalPoint $focalPoint,
        public array $alt,
        public array $title,
        public int $revision,
        public string $createdBy,
        public string $updatedBy,
        public string $createdAt,
        public string $updatedAt,
        public ?string $folderId = null,
        public ?WorkingCopy $copy = null,
        public bool $sample = false,
        public ?string $placeholder = null,
    ) {}

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $text = static fn(string $column): string => is_scalar($row[$column] ?? null)
            ? (string) $row[$column]
            : throw new UnexpectedValueException(sprintf('Asset row has no "%s".', $column));
        $number = static fn(string $column): ?int => is_numeric($row[$column] ?? null) ? (int) $row[$column] : null;
        $focus = is_numeric($row['focal_x'] ?? null) && is_numeric($row['focal_y'] ?? null)
            ? new FocalPoint((float) $row['focal_x'], (float) $row['focal_y'])
            : null;
        $copyWidth = $number('copy_width');
        $copyHeight = $number('copy_height');
        $copyMime = $row['copy_mime'] ?? null;

        return new self(
            id: $text('id'),
            kind: AssetKind::from($text('kind')),
            mime: $text('mime'),
            size: (int) $text('size'),
            name: $text('name'),
            file: $text('file'),
            width: $number('width'),
            height: $number('height'),
            orientation: $number('orientation') ?? 1,
            hash: $text('hash'),
            focalPoint: $focus,
            alt: self::texts($row['alt'] ?? null),
            title: self::texts($row['title'] ?? null),
            revision: $number('revision') ?? 1,
            createdBy: $text('created_by'),
            updatedBy: $text('updated_by'),
            createdAt: $text('created_at'),
            updatedAt: $text('updated_at'),
            folderId: is_string($row['folder_id'] ?? null) ? $row['folder_id'] : null,
            copy: $copyWidth !== null && $copyHeight !== null && is_string($copyMime)
                ? new WorkingCopy($copyWidth, $copyHeight, $copyMime)
                : null,
            sample: is_numeric($row['sample'] ?? null) && (int) $row['sample'] === 1,
            placeholder: is_string($row['placeholder'] ?? null) ? $row['placeholder'] : null,
        );
    }

    /**
     * The path of the original's address, from the installation's root. It
     * ends in the file name, with `.bin` after that of a page or a script.
     */
    public function path(): string
    {
        $suffix = FileTypes::isWeb($this->extension()) ? '.bin' : '';

        return "media/{$this->id}/r{$this->revision}/{$this->file}{$suffix}";
    }

    /**
     * The extension of its file name, lower case and without its dot.
     */
    public function extension(): string
    {
        return pathinfo($this->file, PATHINFO_EXTENSION);
    }

    /**
     * Whether browsers only ever download it, never open it in the site's
     * origin: every document and file but captions, which a `<track>` reads.
     */
    public function isDownload(): bool
    {
        return $this->kind === AssetKind::File
            || ($this->kind === AssetKind::Document && ! in_array($this->mime, FileTypes::CAPTIONS, true));
    }

    /**
     * The stored file name without its extension, which derived images keep.
     */
    public function stem(): string
    {
        return pathinfo($this->file, PATHINFO_FILENAME);
    }

    /**
     * Texts by language from a stored JSON object; anything else reads as none.
     *
     * @return array<string, string>
     */
    private static function texts(mixed $json): array
    {
        try {
            $decoded = is_string($json) ? json_decode($json, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return [];
        }

        return is_array($decoded)
            ? array_filter(array_filter($decoded, is_string(...)), is_string(...), ARRAY_FILTER_USE_KEY)
            : [];
    }
}
