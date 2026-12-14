<?php

declare(strict_types=1);

namespace Croon\Schema\Seeders;

use Croon\Media\Asset;
use Croon\Media\FocalPoint;
use Croon\Schema\Locales;
use JsonSerializable;

/**
 * An asset a seeder's values use, carried with it: its ID, which the values
 * name, what the media library keeps about it (the uploaded name, alt texts
 * and titles by language, the focal point, and the names of the folders it
 * is filed in, from the top), and its original, copied next to the seeders
 * (`file`, `assets/{id}/{stored name}` under `schema/seeders/`), and
 * `sample: true` for a sample file. Another
 * installation that lacks the asset creates it from these; one that has it
 * by ID uses its own.
 */
final readonly class SeederAsset implements JsonSerializable
{
    /** The properties an entry of a seeder's `assets` may have. */
    private const array KEYS = ['id', 'file', 'name', 'alt', 'title', 'focalPoint', 'folder', 'sample'];

    /**
     * @param  array<string, string>  $alt  by language code
     * @param  array<string, string>  $title  by language code
     * @param  list<string>  $folder  folder names from the top; empty for the library's root
     */
    public function __construct(
        public string $id,
        public string $file,
        public string $name,
        public array $alt,
        public array $title,
        public ?FocalPoint $focalPoint,
        public array $folder,
        public bool $sample = false,
    ) {}

    /**
     * What a seeder carries of `$asset`, filed in the folders `$folder`.
     *
     * @param  list<string>  $folder
     */
    public static function of(Asset $asset, array $folder): self
    {
        return new self($asset->id, SeederFiles::ASSETS . "/{$asset->id}/{$asset->file}", $asset->name, $asset->alt, $asset->title, $asset->focalPoint, $folder, $asset->sample);
    }

    /**
     * Reads one entry of a seeder's `assets`, adding what is wrong to
     * `$errors` under `$key`; null when it does not read.
     *
     * @param  array<string, string>  $errors
     */
    public static function read(mixed $data, string $key, array &$errors): ?self
    {
        if (! is_array($data)) {
            $errors[$key] = 'invalid';

            return null;
        }

        $id = is_string($data['id'] ?? null) && preg_match(Seeder::UUID_PATTERN, $data['id']) === 1 ? $data['id'] : null;
        $file = $data['file'] ?? null;
        $name = $data['name'] ?? null;
        $alt = self::texts($data['alt'] ?? []);
        $title = self::texts($data['title'] ?? []);
        $focalPoint = ($data['focalPoint'] ?? null) === null ? null : FocalPoint::from($data['focalPoint']);
        $folder = $data['folder'] ?? [];
        $sample = $data['sample'] ?? false;
        $count = count($errors);

        if ($id === null) {
            $errors["{$key}.id"] = 'invalid';
        }

        // Only the asset's own folder: a path that climbs out of it is never read.
        if (! is_string($file) || $id === null || preg_match('#^' . SeederFiles::ASSETS . '/' . preg_quote($id, '#') . '/[^/\\\\]+$#D', $file) !== 1 || str_contains($file, '..')) {
            $errors["{$key}.file"] = 'invalid';
        }

        if (! is_string($name) || trim($name) === '') {
            $errors["{$key}.name"] = 'invalid';
        }

        if ($alt === null) {
            $errors["{$key}.alt"] = 'invalid';
        }

        if ($title === null) {
            $errors["{$key}.title"] = 'invalid';
        }

        if (($data['focalPoint'] ?? null) !== null && $focalPoint === null) {
            $errors["{$key}.focalPoint"] = 'invalid';
        }

        if (! is_array($folder) || ! array_is_list($folder) || array_filter($folder, static fn(mixed $name): bool => ! is_string($name) || trim($name) === '') !== []) {
            $errors["{$key}.folder"] = 'invalid';
        }

        if (! is_bool($sample)) {
            $errors["{$key}.sample"] = 'invalid';
        }

        foreach (array_diff(array_keys($data), self::KEYS) as $unknown) {
            $errors["{$key}.{$unknown}"] = 'unknown';
        }

        if (count($errors) > $count || $id === null || ! is_string($file) || ! is_string($name) || $alt === null || $title === null || ! is_array($folder) || ! is_bool($sample)) {
            return null;
        }

        return new self($id, $file, $name, $alt, $title, $focalPoint, array_values(array_filter($folder, is_string(...))), $sample);
    }

    /**
     * `sample` is written only for a sample file, so the files of the
     * others stay as they were.
     *
     * @return array{id: string, file: string, name: string, alt: object, title: object, focalPoint: array{x: float, y: float}|null, folder: list<string>, sample?: true}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'file' => $this->file,
            'name' => $this->name,
            'alt' => (object) $this->alt,
            'title' => (object) $this->title,
            'focalPoint' => $this->focalPoint?->toArray(),
            'folder' => $this->folder,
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
