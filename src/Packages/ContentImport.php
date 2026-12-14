<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Content\Record;
use Croon\Content\RecordRepository;
use Croon\Jobs\ConvertingModels;
use Croon\Media\Asset;
use Croon\Media\AssetFolder;
use Croon\Media\AssetFolderRepository;
use Croon\Media\AssetFolders;
use Croon\Media\AssetLibrary;
use Croon\Media\AssetRepository;
use Croon\Media\ChunkedUploads;
use Croon\Media\Upload;
use Croon\Project\ProjectSettingsRepository;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Validation\ValidationFailed;

/**
 * Writes the content a package carries into this installation, upserting
 * by UUID: a folder, asset, or record with the UUID here is replaced by
 * the package's, one only in the package is added, and one only here
 * stays; a singleton's record replaces the one here whatever its UUID.
 * An asset or record here that already is what the package carries is
 * left untouched and counted as unchanged (`changesAsset()`,
 * `changesRecord()`, which the import's preview counts with too).
 * Everything goes through the same paths as the panel: records
 * through the repository (index, links, asset usage, the sync API's change
 * log, webhooks), after the model's write check (`ConvertingModels`), and
 * assets through the media library, with the checks of an upload.
 */
final readonly class ContentImport
{
    public function __construct(
        private RecordRepository $records,
        private ConvertingModels $converting,
        private RecordCheck $check,
        private AssetRepository $assets,
        private AssetLibrary $library,
        private AssetFolderRepository $folderRows,
        private ChunkedUploads $uploads,
        private ProjectSettingsRepository $settings,
        private Clock $clock,
    ) {}

    /**
     * Writes the folder tree, parents first, and returns where each of the
     * package's folders is here, by its ID: the folder itself, or a sibling
     * here with the same name, which folder names cannot share. A folder
     * that would take a sibling's name keeps its own here.
     *
     * @param  list<array<mixed>>  $folders
     * @return array{map: array<string, string>, created: int, updated: int}
     *
     * @throws PackageRefused `package_invalid`
     */
    public function folders(array $folders, string $actorId): array
    {
        $this->folderRows->lock();
        $plan = $this->plan($folders, $actorId);

        foreach ($plan['created'] as $folder) {
            $this->folderRows->insert($folder);
        }

        foreach ($plan['updated'] as $folder) {
            $this->folderRows->update($folder);
        }

        return ['map' => $plan['map'], 'created' => count($plan['created']), 'updated' => count($plan['updated'])];
    }

    /**
     * Where each of the package's folders would be here, by its ID, as
     * `folders()` would place them, writing nothing: the preview compares
     * assets with it.
     *
     * @param  list<array<mixed>>  $folders
     * @return array<string, string>
     *
     * @throws PackageRefused `package_invalid`
     */
    public function folderMap(array $folders): array
    {
        return $this->plan($folders, '')['map'];
    }

    /**
     * Whether writing `$asset` would change the asset here: its file (see
     * `changesFile()`), its texts, focal point, folder (`$folderId`, where
     * its folder is here), or whether it is a sample.
     */
    public static function changesAsset(Asset $here, PackageAsset $asset, ?string $folderId, ?string $fileHash): bool
    {
        return self::changesFile($here, $asset, $fileHash)
            || ! self::sameTexts($here->alt, $asset->alt)
            || ! self::sameTexts($here->title, $asset->title)
            || $here->focalPoint?->toArray() !== $asset->focalPoint?->toArray()
            || $here->folderId !== $folderId
            || $here->sample !== $asset->sample;
    }

    /**
     * Whether importing `$record` would change the record here with its
     * UUID: anything the package carries of it, as `RecordRepository::import()`
     * stores it. Its creator and last editor count only when the package
     * names them.
     */
    public static function changesRecord(Record $here, Record $record): bool
    {
        $published = $record->published !== null;
        $samePublished = $here->published === null || $record->published === null
            ? $here->published === $record->published
            : Record::sameValues($here->published, $record->published);

        return $here->modelId !== $record->modelId
            || $here->position !== $record->position
            || ! Record::sameValues($here->draft, $record->draft)
            || $here->draftLocales !== $record->draftLocales
            || ! $samePublished
            || $here->publishedLocales !== ($published ? $record->publishedLocales : null)
            || $here->createdAt !== $record->createdAt
            || $here->updatedAt !== $record->updatedAt
            || $here->publishedAt !== $record->publishedAt
            || $here->firstPublishedAt !== $record->firstPublishedAt
            || $here->publishedUpdatedAt !== ($published ? $record->publishedUpdatedAt ?? $record->publishedAt ?? $record->updatedAt : null)
            || ($record->createdBy !== null && $here->createdBy !== $record->createdBy)
            || ($record->updatedBy !== null && $here->updatedBy !== $record->updatedBy)
            || $here->sample !== $record->sample
            || $here->sampleEdited !== ($record->sample && $record->sampleEdited);
    }

    /**
     * Writes one asset. Its original, copied out of the package to
     * `$file`, whose SHA-256 the package lists as `$fileHash`, makes a new
     * asset or replaces this one's file when its contents differ; texts, focal point, folder, and whether it is a
     * sample follow the package.
     * Returns `created`, `updated`, `unchanged` (an asset here that already
     * is what the package carries, left untouched), or why it was skipped:
     * `no_file` (an asset this installation lacks, from a package without
     * media) or `refused` (a file the media library does not take here).
     *
     * @param  array<string, string>  $folders  where the package's folders are here
     */
    public function asset(PackageAsset $asset, ?string $file, ?string $fileHash, array $folders, string $actorId): string
    {
        $here = $this->assets->find($asset->id);
        $folderId = $asset->folderId === null ? null : $folders[$asset->folderId] ?? null;

        try {
            if ($here === null) {
                if ($file === null) {
                    return 'no_file';
                }

                $this->library->import($asset->id, $this->upload($file, $asset, $actorId), basename($asset->file ?? $asset->name), $asset->alt, $asset->title, $asset->focalPoint, $folderId, $actorId);
                $this->assets->markSample($asset->id, $asset->sample);

                return 'created';
            }

            if (! self::changesAsset($here, $asset, $folderId, $file === null ? null : $fileHash)) {
                return 'unchanged';
            }

            if ($file !== null && self::changesFile($here, $asset, $fileHash)) {
                $here = $this->library->replace($here, $this->upload($file, $asset, $actorId), $actorId, file: basename($asset->file ?? $asset->name));
            }
        } catch (ValidationFailed) {
            return 'refused';
        }

        $this->library->update($here, $asset->alt, $asset->title, true, $asset->focalPoint, $actorId);
        $this->assets->markSample($here->id, $asset->sample);

        if ($here->folderId !== $folderId) {
            $this->assets->moveTo([$here->id], $folderId);
        }

        return 'updated';
    }

    /**
     * Writes one record whose model `$schema` has, and returns `created`,
     * `updated`, or `unchanged` (a record here that already is the
     * package's, left untouched); `$sourceFields` are the fields its model
     * had in the package. The record of a singleton replaces the one here
     * even when their UUIDs differ: the package's records win, and a
     * singleton has one.
     *
     * @param  list<string>  $sourceFields
     * @return 'created'|'updated'|'unchanged'
     *
     * @throws PackageRefused `schema_mismatch` when its model or one of its fields is not here
     */
    public function record(Record $record, Schema $schema, array $sourceFields, string $actorId): string
    {
        $model = $schema->model($record->modelId);

        if ($model === null || $this->check->problems($record, $model, $schema, false, $sourceFields)['missingFields'] !== []) {
            throw new PackageRefused('schema_mismatch', ['models' => [$record->modelId]]);
        }

        $this->converting->beforeWrite($model->id);
        $replaced = false;

        // A singleton has one record: the package's replaces one here with another UUID.
        if ($model->kind === ModelKind::Singleton) {
            foreach ($this->records->batch($model->id, null, 10) as $here) {
                if ($here->id !== $record->id) {
                    $this->records->delete($here, $model);
                    $replaced = true;
                }
            }
        }

        $here = $this->records->find($record->id);

        if (! $replaced && $here !== null && ! self::changesRecord($here, $record)) {
            return 'unchanged';
        }

        return $this->records->import($record, $model, $schema, $actorId) && ! $replaced ? 'created' : 'updated';
    }

    /**
     * An upload made from the original copied out of the package, checked
     * as one sent by a client.
     *
     * @throws ValidationFailed
     */
    private function upload(string $file, PackageAsset $asset, string $actorId): Upload
    {
        return $this->uploads->fromFile($file, $asset->name, $actorId, $this->settings->get()->maxUploadBytes());
    }

    /**
     * Where each of the package's folders goes here, and the folders to
     * create and rename or move, as changed by `$actorId`.
     *
     * @param  list<array<mixed>>  $folders
     * @return array{map: array<string, string>, created: list<AssetFolder>, updated: list<AssetFolder>}
     *
     * @throws PackageRefused `package_invalid`
     */
    private function plan(array $folders, string $actorId): array
    {
        $byId = [];

        foreach ($folders as $folder) {
            $id = $folder['id'] ?? null;
            $name = is_string($folder['name'] ?? null) ? trim($folder['name']) : '';
            $parent = $folder['parentId'] ?? null;

            if (! is_string($id) || $name === '' || mb_strlen($name) > AssetFolders::NAME_MAX_LENGTH || ($parent !== null && ! is_string($parent))) {
                throw new PackageRefused('package_invalid');
            }

            $byId[$id] = ['name' => $name, 'parentId' => $parent];
        }

        $here = [];

        foreach ($this->folderRows->all() as $folder) {
            $here[$folder->id] = $folder;
        }

        $plan = ['map' => [], 'created' => [], 'updated' => []];
        $now = Timestamp::format($this->clock->now());

        foreach (self::parentsFirst($byId) as $id) {
            ['name' => $name, 'parentId' => $parent] = $byId[$id];
            $parentHere = $parent === null ? null : $plan['map'][$parent] ?? null;
            $sibling = self::sibling($here, $name, $parentHere, $id);
            $existing = $here[$id] ?? null;

            if ($existing === null && $sibling !== null) {
                $plan['map'][$id] = $sibling->id;

                continue;
            }

            $plan['map'][$id] = $id;

            if ($existing === null) {
                $here[$id] = new AssetFolder($id, $parentHere, $name, $actorId, $actorId, $now, $now);
                $plan['created'][] = $here[$id];
            } elseif ($sibling === null && ($existing->name !== $name || $existing->parentId !== $parentHere)) {
                $here[$id] = $existing->with($name, $parentHere, $actorId, $now);
                $plan['updated'][] = $here[$id];
            }
        }

        return $plan;
    }

    /**
     * Whether the package's original would replace the file here: it
     * carries one (`$fileHash`, its SHA-256 in the package, null when it
     * carries none) whose contents are neither those the asset was made
     * from where the package was made (`hash`), nor those this asset was
     * made from, as one imported from a package was. An original is stored
     * without its personal metadata, so the file a package carries may
     * differ from the upload its `hash` is of.
     */
    private static function changesFile(Asset $here, PackageAsset $asset, ?string $fileHash): bool
    {
        return $fileHash !== null && $here->hash !== $asset->hash && $here->hash !== $fileHash;
    }

    /**
     * Whether two sets of texts by language hold the same, in any order.
     *
     * @param  array<string, string>  $a
     * @param  array<string, string>  $b
     */
    private static function sameTexts(array $a, array $b): bool
    {
        ksort($a);
        ksort($b);

        return $a === $b;
    }

    /**
     * A folder here, other than `$id`, in `$parentId` with `$name`, ignoring case.
     *
     * @param  array<string, AssetFolder>  $here
     */
    private static function sibling(array $here, string $name, ?string $parentId, string $id): ?AssetFolder
    {
        foreach ($here as $folder) {
            if ($folder->id !== $id && $folder->parentId === $parentId && mb_strtolower($folder->name) === mb_strtolower($name)) {
                return $folder;
            }
        }

        return null;
    }

    /**
     * Folder IDs with every parent before its children; a folder whose
     * parent the package lacks, or that sits in a cycle, comes as a top one.
     *
     * @param  array<string, array{name: string, parentId: string|null}>  $folders
     * @return list<string>
     */
    private static function parentsFirst(array $folders): array
    {
        $ordered = [];
        $placed = [];
        $children = [];

        foreach ($folders as $id => $folder) {
            $parent = $folder['parentId'];
            $children[$parent !== null && isset($folders[$parent]) ? $parent : ''][] = $id;
        }

        $queue = $children[''] ?? [];

        while ($queue !== []) {
            $id = array_shift($queue);

            if (isset($placed[$id])) {
                continue;
            }

            $placed[$id] = true;
            $ordered[] = $id;
            array_push($queue, ...($children[$id] ?? []));
        }

        foreach (array_keys($folders) as $id) {
            if (! isset($placed[$id])) {
                $ordered[] = $id;
            }
        }

        return $ordered;
    }
}
