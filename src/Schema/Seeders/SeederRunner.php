<?php

declare(strict_types=1);

namespace Croon\Schema\Seeders;

use Croon\Content\RecordRepository;
use Croon\Content\UniqueValues;
use Croon\Media\AssetFolders;
use Croon\Media\AssetLibrary;
use Croon\Media\AssetRepository;
use Croon\Media\ChunkedUploads;
use Croon\Operations\OperationConflict;
use Croon\Project\ProjectSettingsRepository;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Validation\ValidationFailed;

/**
 * Runs one production seeder: creates its record only if it does not
 * exist. A record with its UUID here, or the one record of a singleton,
 * means the seeder is skipped and nothing is touched. Otherwise the assets
 * it carries that this installation lacks by ID are created from their
 * files through the media library, with the same checks as an upload (its
 * name, the project's upload size, and the library's own), in
 * the folders they were filed in; those it has are used as they are. Then
 * the record is created with its UUID, languages, and position, and
 * published when the seeder is, through the record repository, as
 * `records.create` and `records.publish` write: index, links, asset
 * usage, the sync API's change log, and webhooks (`record.published`).
 */
final readonly class SeederRunner
{
    public function __construct(
        private SeederFiles $files,
        private RecordRepository $records,
        private UniqueValues $unique,
        private AssetRepository $assets,
        private AssetLibrary $library,
        private AssetFolders $folders,
        private ChunkedUploads $uploads,
        private ProjectSettingsRepository $settings,
    ) {}

    /**
     * @return string `created` or `skipped` (see `SeederLog`)
     *
     * @throws OperationConflict `seeder_invalid` when its model is missing, a unique value is taken meanwhile, or an asset's file is missing or refused
     */
    public function run(PendingSeeder $pending, Schema $schema, string $actorId): string
    {
        $model = $pending->model ?? throw new OperationConflict('seeder_invalid', ['seeder' => $pending->seeder->id]);

        if ($this->records->find($pending->seeder->id) !== null || ($model->kind === ModelKind::Singleton && $this->records->countForModel($model->id) > 0)) {
            return SeederLog::SKIPPED;
        }

        if ($this->unique->clashes($model, $pending->values, null) !== []) {
            throw new OperationConflict('seeder_invalid', ['seeder' => $pending->seeder->id]);
        }

        $this->createAssets($pending->seeder, $actorId);
        $record = $this->records->create($model, $schema, $pending->values, $pending->locales, $actorId, $pending->seeder->id, $pending->seeder->position, $pending->seeder->sample);

        if ($pending->seeder->published) {
            $this->records->publish($record, $model, $schema, $actorId);
        }

        return SeederLog::CREATED;
    }

    /**
     * Creates the assets the seeder carries that are not here by ID.
     *
     * @throws OperationConflict `seeder_invalid`
     */
    private function createAssets(Seeder $seeder, string $actorId): void
    {
        $here = $this->assets->findMany(array_map(static fn(SeederAsset $asset): string => $asset->id, $seeder->assets));

        foreach ($seeder->assets as $asset) {
            if (isset($here[$asset->id])) {
                continue;
            }

            $path = $this->files->path(SeederFiles::FOLDER . '/' . $asset->file);

            if (! is_file($path)) {
                throw new OperationConflict('seeder_invalid', ['seeder' => $seeder->id, 'asset' => $asset->id]);
            }

            try {
                $upload = $this->uploads->fromFile($path, $asset->name, $actorId, $this->settings->get()->maxUploadBytes());
            } catch (ValidationFailed) {
                throw new OperationConflict('seeder_invalid', ['seeder' => $seeder->id, 'asset' => $asset->id]);
            }

            try {
                $this->library->import($asset->id, $upload, basename($asset->file), $asset->alt, $asset->title, $asset->focalPoint, $this->folders->ensurePath($asset->folder, $actorId), $actorId);
                $this->assets->markSample($asset->id, $asset->sample);
            } catch (ValidationFailed) {
                $this->uploads->remove($upload);

                throw new OperationConflict('seeder_invalid', ['seeder' => $seeder->id, 'asset' => $asset->id]);
            }
        }
    }
}
