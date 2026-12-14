<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Auth\Permission;
use Croon\Content\RecordPresenter;
use Croon\Media\Asset;
use Croon\Media\AssetFolder;
use Croon\Media\AssetFolders;
use Croon\Media\AssetLibrary;
use Croon\Media\AssetPresenter;
use Croon\Media\AssetRepository;
use Croon\Media\AssetUsage;
use Croon\Media\ChunkedUploads;
use Croon\Media\Upload;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Base of the media library's operations. Reading the library is part of
 * working on content (`content.manage`); changing it needs `media.manage`,
 * which the built-in roles have and custom roles may grant. Assets are
 * shared by every model and language, so a content scope does not limit
 * them, but where an asset is used lists only records the actor reads.
 */
abstract readonly class AssetOperation implements Operation
{
    /** Records listed where an asset is used; `total` counts them all. */
    public const int USAGE_LIMIT = 50;

    public function __construct(
        protected AssetRepository $assets,
        protected AssetLibrary $library,
        protected ChunkedUploads $uploads,
        protected AssetPresenter $presenter,
        protected AssetUsage $usage,
        protected LiveSchema $schema,
        protected AssetFolders $folders,
    ) {}

    public function permission(): Permission
    {
        return Permission::ManageMedia;
    }

    public function changesData(): bool
    {
        return true;
    }

    /**
     * @param  array<mixed>  $input
     *
     * @throws ValidationFailed
     */
    protected static function assetId(array $input): AssetIdInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $reader->validate();

        return new AssetIdInput((string) $id);
    }

    /**
     * @throws ResourceNotFound
     */
    protected function find(string $id): Asset
    {
        return $this->assets->find($id) ?? throw new ResourceNotFound(sprintf('Asset "%s" does not exist.', $id));
    }

    /**
     * A folder named in the input under `$key`: a UUID, or null for the
     * root; `$absent` when the input does not have the key.
     *
     * @param  array<mixed>  $input
     * @param  array<string, string>  $errors
     */
    protected static function folderKey(array $input, string $key, array &$errors, bool &$absent = false): ?string
    {
        $absent = ! array_key_exists($key, $input);

        if ($absent || $input[$key] === null) {
            return null;
        }

        $reader = new Input($input);
        $id = $reader->uuid($key);

        if ($id === null) {
            $errors[$key] = 'invalid';
        }

        return $id;
    }

    /**
     * @throws ResourceNotFound
     */
    protected function findFolder(string $id): AssetFolder
    {
        return $this->folders->find($id) ?? throw new ResourceNotFound(sprintf('Asset folder "%s" does not exist.', $id));
    }

    /**
     * A folder as `assetFolders.list` lists it.
     *
     * @return array<string, mixed>
     */
    protected function presentFolder(AssetFolder $folder): array
    {
        foreach ($this->folders->describe() as $described) {
            if ($described['id'] === $folder->id) {
                return $described;
            }
        }

        throw new ResourceNotFound(sprintf('Asset folder "%s" does not exist.', $folder->id));
    }

    /**
     * A finished upload the actor started for the media library, named by
     * `upload` in the input. One started for a package, which may exceed
     * the project's upload limit, is no upload here.
     *
     * @throws ValidationFailed `upload` → `unknown` (missing, expired, someone else's, or for a package)
     */
    protected function upload(string $id, OperationContext $context): Upload
    {
        $upload = $this->uploads->find($id, $context->actor->id);

        return $upload !== null && $upload->purpose === Upload::MEDIA ? $upload : throw new ValidationFailed(['upload' => 'unknown']);
    }

    /**
     * The working copy named by `copy` in the input: an upload's ID, or null
     * when it has none.
     *
     * @param  array<mixed>  $input
     * @param  array<string, string>  $errors
     */
    protected static function copyKey(array $input, array &$errors): ?string
    {
        $copy = $input['copy'] ?? null;

        if ($copy === null) {
            return null;
        }

        if (! is_string($copy) || preg_match('/^' . Upload::ID_PATTERN . '$/D', $copy) !== 1) {
            $errors['copy'] = 'invalid';

            return null;
        }

        return $copy;
    }

    /**
     * The upload of a working copy, which the actor started too, for the
     * media library.
     *
     * @throws ValidationFailed `copy` → `unknown` (missing, expired, someone else's, or for a package)
     */
    protected function copyUpload(?string $id, OperationContext $context): ?Upload
    {
        if ($id === null) {
            return null;
        }

        $upload = $this->uploads->find($id, $context->actor->id);

        return $upload !== null && $upload->purpose === Upload::MEDIA ? $upload : throw new ValidationFailed(['copy' => 'unknown']);
    }

    /**
     * Where an asset is used, as far as the actor reads: records
     * without their values, each with its title and model's ID, and the
     * project settings that use it (`seo.favicon`, `seo.appleTouchIcon`, `seo.locales.ca.image`).
     *
     * @return array{links: list<array{record: array<string, mixed>, title: string, modelId: string}>, total: int, settings: list<string>}
     */
    protected function usageOf(Asset $asset, OperationContext $context): array
    {
        $schema = $this->schema->load();
        $reads = static fn(Model $model): bool => $context->actor->access->scope->reads($model->id);
        ['records' => $records, 'total' => $total] = $this->usage->find($asset->id, $schema, self::USAGE_LIMIT, $reads);
        $presenter = new RecordPresenter($this->usage->types());
        $links = [];

        foreach ($records as $record) {
            $model = $schema->model($record->modelId);

            if ($model !== null) {
                $links[] = $presenter->listed($record, $model, $schema);
            }
        }

        return ['links' => $links, 'total' => $total, 'settings' => $this->usage->settings($asset->id)];
    }

    /**
     * Texts by language (`alt`, `title`) applied to the current ones: only
     * the languages sent change, and an empty text or null removes one.
     * Languages must be the project's.
     *
     * @param  array<mixed>  $input
     * @param  array<string, string>  $current
     * @param  array<string, string>  $errors
     * @return array<string, string>|null null when the input has no `$key`
     */
    protected static function texts(array $input, string $key, int $maxLength, array $current, Schema $schema, array &$errors): ?array
    {
        if (! array_key_exists($key, $input)) {
            return null;
        }

        $texts = $input[$key];

        if (! is_array($texts) || ($texts !== [] && array_is_list($texts))) {
            $errors[$key] = 'invalid';

            return null;
        }

        foreach ($texts as $locale => $text) {
            $locale = (string) $locale;

            if (! in_array($locale, $schema->localeCodes(), true)) {
                $errors["{$key}.{$locale}"] = 'unknown_locale';
            } elseif ($text !== null && ! is_string($text)) {
                $errors["{$key}.{$locale}"] = 'invalid';
            } elseif (mb_strlen(trim($text ?? '')) > $maxLength) {
                $errors["{$key}.{$locale}"] = 'too_long';
            } elseif (trim($text ?? '') === '') {
                unset($current[$locale]);
            } else {
                $current[$locale] = trim($text);
            }
        }

        // In the project's order of languages.
        $ordered = [];

        foreach ($schema->localeCodes() as $locale) {
            if (isset($current[$locale])) {
                $ordered[$locale] = $current[$locale];
            }
        }

        return $ordered;
    }
}
