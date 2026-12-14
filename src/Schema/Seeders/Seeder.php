<?php

declare(strict_types=1);

namespace Croon\Schema\Seeders;

use Croon\Schema\Ids;
use Croon\Schema\Locales;
use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * A production seeder: a record marked as initial data, as it travels with
 * the schema files to every installation of the project
 * (`schema/seeders/{model apiKey}/{record id}.json`). Its `id` is the
 * record's UUID, the same everywhere, which is how another installation
 * knows whether it already has the record: it creates it only when it
 * does not. It keeps the record's status (`published` when it has a
 * published version), its languages (null when it follows every one), its
 * place in the model's manual order, the values sites see (the published
 * version when there is one, else the draft) keyed by field ID as stored,
 * the assets those values use (see `SeederAsset`), and whether the
 * record is sample content (`sample`), so content left for the client to
 * replace is still told from theirs where it arrives.
 */
final readonly class Seeder implements JsonSerializable
{
    public const string UUID_PATTERN = '/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D';

    /** The properties a seeder may have. */
    private const array KEYS = ['id', 'modelId', 'status', 'locales', 'position', 'sample', 'values', 'assets'];

    /**
     * @param  string  $file  path under the schema folder, `seeders/{model apiKey}/{id}.json`
     * @param  list<string>|null  $locales
     * @param  array<string, mixed>  $values  stored values, by field ID
     * @param  list<SeederAsset>  $assets
     */
    public function __construct(
        public string $id,
        public string $file,
        public string $modelId,
        public bool $published,
        public ?array $locales,
        public int $position,
        public array $values,
        public array $assets,
        public bool $sample = false,
    ) {}

    /**
     * Where the seeder of record `$id` of the model `$apiKey` is written.
     */
    public static function fileFor(string $apiKey, string $id): string
    {
        return SeederFiles::FOLDER . "/{$apiKey}/{$id}.json";
    }

    /**
     * Reads a seeder file (`$file`, a path under the schema folder), whose
     * name must be its ID.
     *
     * @throws ValidationFailed with keys as JSON paths of the file
     */
    public static function read(mixed $data, string $file): self
    {
        if (! is_array($data) || array_is_list($data)) {
            throw new ValidationFailed(['id' => 'invalid']);
        }

        $errors = [];
        $id = is_string($data['id'] ?? null) && preg_match(self::UUID_PATTERN, $data['id']) === 1 ? $data['id'] : null;
        $modelId = is_string($data['modelId'] ?? null) && preg_match(Ids::MODEL_PATTERN, $data['modelId']) === 1 ? $data['modelId'] : null;
        $status = $data['status'] ?? null;
        $locales = self::locales($data['locales'] ?? null);
        $position = $data['position'] ?? null;
        $values = $data['values'] ?? null;
        $assets = [];

        if ($id === null) {
            $errors['id'] = 'invalid';
        } elseif (basename($file) !== "{$id}.json") {
            $errors['id'] = 'file_name_mismatch';
        }

        if ($modelId === null) {
            $errors['modelId'] = 'invalid';
        }

        if ($status !== 'published' && $status !== 'draft') {
            $errors['status'] = 'invalid';
        }

        if ($locales === false) {
            $errors['locales'] = 'invalid';
        }

        if (! is_int($position)) {
            $errors['position'] = 'invalid';
        }

        if (! is_array($values) || ($values !== [] && array_is_list($values)) || array_filter(array_keys($values), static fn(int|string $key): bool => preg_match(Ids::FIELD_PATTERN, (string) $key) !== 1) !== []) {
            $errors['values'] = 'invalid';
        }

        $sample = $data['sample'] ?? false;

        if (! is_bool($sample)) {
            $errors['sample'] = 'invalid';
        }

        $listed = $data['assets'] ?? [];

        if (! is_array($listed) || ! array_is_list($listed)) {
            $errors['assets'] = 'invalid';
        } else {
            foreach ($listed as $index => $entry) {
                $asset = SeederAsset::read($entry, "assets.{$index}", $errors);

                if ($asset !== null) {
                    $assets[] = $asset;
                }
            }
        }

        foreach (array_diff(array_keys($data), self::KEYS) as $key) {
            $errors[(string) $key] = 'unknown';
        }

        if ($errors !== [] || $id === null || $modelId === null || $locales === false || ! is_int($position) || ! is_array($values) || ! is_bool($sample)) {
            throw new ValidationFailed($errors);
        }

        return new self($id, $file, $modelId, $status === 'published', $locales, $position, array_filter($values, is_string(...), ARRAY_FILTER_USE_KEY), $assets, $sample);
    }

    /**
     * The assets this seeder carries, by ID.
     *
     * @return array<string, SeederAsset>
     */
    public function assetsById(): array
    {
        return array_column($this->assets, null, 'id');
    }

    /**
     * `sample` is written only for a sample record, so the files of the
     * others read and hash as they always did.
     *
     * @return array{id: string, modelId: string, status: string, locales: list<string>|null, position: int, sample?: true, values: object, assets: list<SeederAsset>}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'modelId' => $this->modelId,
            'status' => $this->published ? 'published' : 'draft',
            'locales' => $this->locales,
            'position' => $this->position,
            ...($this->sample ? ['sample' => true] : []),
            'values' => (object) $this->values,
            'assets' => $this->assets,
        ];
    }

    /**
     * A list of distinct language codes, null for every language, or false
     * when it is neither.
     *
     * @return list<string>|null|false
     */
    private static function locales(mixed $value): array|false|null
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            return false;
        }

        $codes = [];

        foreach ($value as $code) {
            if (! is_string($code) || preg_match(Locales::PATTERN, $code) !== 1 || in_array($code, $codes, true)) {
                return false;
            }

            $codes[] = $code;
        }

        return $codes;
    }
}
