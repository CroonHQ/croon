<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Media\Asset;
use Croon\Media\FocalPoint;
use Croon\Schema\Locales;
use Croon\Schema\Seeders\Seeder;

/**
 * An asset as a content package carries it, one JSON line in
 * `content/assets.jsonl`: what a production seeder carries of it (its
 * ID, the uploaded name, alt texts and titles by language, the focal
 * point) with the folder it is filed in, by ID, its SHA-256 hash, and its
 * original's path in the package (`media/{id}/{stored name}`), or null
 * when the package was made without the media library, and `sample: true`
 * for a sample file.
 */
final readonly class PackageAsset
{
    /**
     * @param  array<string, string>  $alt
     * @param  array<string, string>  $title
     */
    public function __construct(
        public string $id,
        public ?string $file,
        public string $name,
        public array $alt,
        public array $title,
        public ?FocalPoint $focalPoint,
        public ?string $folderId,
        public string $hash,
        public bool $sample = false,
    ) {}

    public static function of(Asset $asset, bool $media): self
    {
        return new self($asset->id, $media ? self::pathOf($asset) : null, $asset->name, $asset->alt, $asset->title, $asset->focalPoint, $asset->folderId, $asset->hash, $asset->sample);
    }

    /**
     * Where a package keeps the original of `$asset`.
     */
    public static function pathOf(Asset $asset): string
    {
        return "media/{$asset->id}/{$asset->file}";
    }

    /**
     * Reads one line, or null when it is not an asset this format writes.
     */
    public static function read(mixed $data): ?self
    {
        if (! is_array($data)) {
            return null;
        }

        $id = $data['id'] ?? null;
        $file = $data['file'] ?? null;
        $name = $data['name'] ?? null;
        $folderId = $data['folderId'] ?? null;
        $hash = $data['hash'] ?? null;
        $alt = self::texts($data['alt'] ?? []);
        $title = self::texts($data['title'] ?? []);
        $focalPoint = ($data['focalPoint'] ?? null) === null ? null : FocalPoint::from($data['focalPoint']);
        $uuid = static fn(mixed $value): bool => is_string($value) && preg_match(Seeder::UUID_PATTERN, $value) === 1;

        // Only the asset's own folder: a path that climbs out of it is never read.
        $fileValid = $file === null || (is_string($file) && is_string($id) && preg_match('#^media/' . preg_quote($id, '#') . '/[^/\\\\]+$#D', $file) === 1 && ! str_contains($file, '..'));

        if (! is_string($id) || ! $uuid($id) || ! $fileValid || ! is_string($name) || trim($name) === '' || ($folderId !== null && ! $uuid($folderId))
            || ! is_string($hash) || preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1 || $alt === null || $title === null
            || (($data['focalPoint'] ?? null) !== null && $focalPoint === null)) {
            return null;
        }

        return new self($id, is_string($file) ? $file : null, $name, $alt, $title, $focalPoint, is_string($folderId) ? $folderId : null, $hash, ($data['sample'] ?? false) === true);
    }

    /**
     * @return array{id: string, file: string|null, name: string, alt: object, title: object, focalPoint: array{x: float, y: float}|null, folderId: string|null, hash: string, sample?: true}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'file' => $this->file,
            'name' => $this->name,
            'alt' => (object) $this->alt,
            'title' => (object) $this->title,
            'focalPoint' => $this->focalPoint?->toArray(),
            'folderId' => $this->folderId,
            'hash' => $this->hash,
            ...($this->sample ? ['sample' => true] : []),
        ];
    }

    /**
     * Texts by language code, or null when it is anything else.
     *
     * @return array<string, string>|null
     */
    private static function texts(mixed $value): ?array
    {
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            return null;
        }

        $texts = [];

        foreach ($value as $code => $text) {
            if (! is_string($text) || preg_match(Locales::PATTERN, (string) $code) !== 1) {
                return null;
            }

            $texts[(string) $code] = $text;
        }

        return $texts;
    }
}
