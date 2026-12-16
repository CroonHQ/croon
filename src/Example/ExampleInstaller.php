<?php

declare(strict_types=1);

namespace Croon\Example;

use Croon\Auth\ActorType;
use Croon\Content\Scheduling\ScheduleAction;
use Croon\Content\Scheduling\ScheduleRepository;
use Croon\Install\ProjectFiles;
use Croon\Install\Requirements;
use Croon\Media\AssetFolders;
use Croon\Media\AssetLibrary;
use Croon\Media\AssetRepository;
use Croon\Media\ChunkedUploads;
use Croon\Media\MediaFiles;
use Croon\Media\SamplePicture;
use Croon\Paths;
use Croon\Project\ProjectSettingsEditor;
use Croon\Project\ProjectSettingsRepository;
use Croon\Schema\ApplicationOrigin;
use Croon\Schema\Schema;
use Croon\Schema\SchemaFiles;
use Croon\Schema\Seeders\PendingSeeder;
use Croon\Schema\Seeders\PendingSeeders;
use Croon\Schema\Seeders\Seeder;
use Croon\Schema\Seeders\SeederRunner;
use Croon\Schema\StartingSchema;
use Croon\Support\Clock;
use Croon\Support\Uuid;
use Croon\Users\User;
use DateInterval;
use LogicException;
use Random\Randomizer;

/**
 * Puts the example project (`ExampleProject`) into an installation that
 * is being made, from the installer: its models become the starting
 * schema, as a package's do, in English and one of the example's other
 * languages chosen at random; its images are drawn (`SamplePicture`) and
 * added to the media library as sample files; its records are created as
 * production seeders create theirs, through the record repository, each
 * marked as a sample; and the ones it plans are scheduled, counted from
 * now. The dashboard note says what all of it is and where it is removed
 * (`ExampleRemoval`).
 *
 * It works on the installer's database connection and inside its
 * transaction, so an installation that fails leaves nothing of the
 * example in the database; `discard()` then removes the files it wrote.
 */
final readonly class ExampleInstaller
{
    public function __construct(
        private ExampleProject $project,
        private Paths $paths,
        private SchemaFiles $files,
        private StartingSchema $starting,
        private PendingSeeders $pending,
        private SeederRunner $runner,
        private AssetRepository $assets,
        private AssetLibrary $library,
        private AssetFolders $folders,
        private ChunkedUploads $uploads,
        private MediaFiles $media,
        private ProjectSettingsRepository $settings,
        private ProjectSettingsEditor $projectSettings,
        private ScheduleRepository $schedules,
        private Clock $clock,
        private Randomizer $random,
    ) {}

    /**
     * Why this installation cannot take the example, or null when it can:
     * its images are drawn with PHP's zlib (`zlib_missing`) and kept in
     * `media/`, which must be writable (`media_not_writable`), and its
     * models would replace schema files uploaded with the code, so there
     * must be none (`schema_has_project`).
     */
    public static function unavailable(Paths $paths): ?string
    {
        return match (true) {
            ! function_exists('gzcompress') => 'zlib_missing',
            ! (new Requirements($paths))->canWriteMedia() => 'media_not_writable',
            (new ProjectFiles($paths))->exists() => 'schema_has_project',
            default => null,
        };
    }

    /**
     * Installs the example as `$admin`, the administrator the installer
     * has just created.
     */
    public function install(User $admin): void
    {
        $schema = $this->schema();
        $this->files->save($this->files->load(), $schema);
        $this->starting->apply(Uuid::v7(), ['type' => ActorType::User->value, 'id' => $admin->id, 'name' => $admin->name], ApplicationOrigin::Example);

        $seeders = $this->project->seeders()->read();
        $this->draw($seeders['seeders'], $schema->localeCodes(), $admin->id);
        $pending = $this->pending->find($schema);
        $broken = array_filter($pending['seeders'], static fn(PendingSeeder $seeder): bool => $seeder->problems !== []);

        if ($seeders['errors'] !== [] || $broken !== []) {
            throw new LogicException('The example project does not fit its own schema.');
        }

        foreach ($pending['seeders'] as $seeder) {
            $this->runner->run($seeder, $schema, $admin->id);
        }

        $modelIds = array_column($seeders['seeders'], 'modelId', 'id');

        foreach ($this->project->scheduled() as $recordId => $days) {
            if (isset($modelIds[$recordId])) {
                $this->schedules->set($recordId, $modelIds[$recordId], ScheduleAction::Publish, $this->clock->now()->add(new DateInterval("P{$days}D")), ActorType::User, $admin->id);
            }
        }

        $this->projectSettings->updateNote($this->project->note(), $admin->id);
    }

    /**
     * Removes the files an installation that failed left: the schema
     * files and the images. What it wrote to the database went with the
     * installer's transaction.
     */
    public function discard(): void
    {
        foreach ($this->project->schema()->models() as $model) {
            @unlink($this->paths->schema(SchemaFiles::fileOf($model)));
        }

        @unlink($this->paths->schema(SchemaFiles::PROJECT_FILE));
        @rmdir($this->paths->schema('models'));

        foreach (array_keys($this->project->pictures()) as $assetId) {
            $this->media->remove($assetId);
        }
    }

    /**
     * The example's schema in the languages this installation gets:
     * English, its primary one, and another of the example's.
     */
    private function schema(): Schema
    {
        $schema = $this->project->schema();
        $others = array_slice($schema->locales, 1);

        if ($others === []) {
            return $schema;
        }

        return $schema->withLocales([$schema->locales[0], $others[$this->random->getInt(0, count($others) - 1)]]);
    }

    /**
     * Draws the images the records use and adds them to the media
     * library as sample files, under the IDs the records name, with
     * their texts in the installation's languages.
     *
     * @param  list<Seeder>  $seeders
     * @param  list<string>  $locales
     */
    private function draw(array $seeders, array $locales, string $actorId): void
    {
        $pictures = $this->project->pictures();
        $assets = [];

        foreach ($seeders as $seeder) {
            $assets += $seeder->assetsById();
        }

        foreach (array_diff_key($assets, $this->assets->findMany(array_keys($assets))) as $asset) {
            $picture = $pictures[$asset->id] ?? throw new LogicException(sprintf('The example project has no picture for the asset %s.', $asset->id));
            [$across, $down] = array_map(intval(...), explode(':', $picture['ratio'], 2)) + [1, 1];
            $upload = $this->uploads->fromContents(
                SamplePicture::ofRatio(max(1, $across), max(1, $down), $picture['variant'])->png(),
                $asset->name,
                $actorId,
                $this->settings->get()->maxUploadBytes(),
            );
            $this->library->import($asset->id, $upload, basename($asset->file), self::texts($asset->alt, $locales), self::texts($asset->title, $locales), $asset->focalPoint, $this->folders->ensurePath($asset->folder, $actorId), $actorId);
            $this->assets->markSample($asset->id, $asset->sample);
        }
    }

    /**
     * Texts by language, in the languages of the installation only.
     *
     * @param  array<string, string>  $texts
     * @param  list<string>  $locales
     * @return array<string, string>
     */
    private static function texts(array $texts, array $locales): array
    {
        return array_intersect_key($texts, array_flip($locales));
    }
}
