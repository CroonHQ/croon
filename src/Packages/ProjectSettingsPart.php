<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Previews\PreviewEntry;
use Croon\Previews\PreviewSettings;
use Croon\Project\ProjectImage;
use Croon\Project\ProjectSettings;
use Croon\Project\ProjectSettingsEditor;
use Croon\Project\ProjectSettingsRepository;
use Croon\Schema\CanonicalJson;
use Croon\Seo\SeoDefaults;
use Croon\Sync\SyncSettings;
use Croon\Validation\ValidationFailed;

/**
 * The project settings a project package carries, in
 * `project/settings.json`, and its images beside them (`project/logo.{ext}`,
 * `project/logo-dark.{ext}`, and `project/icon.{ext}`):
 * those that describe the project rather than one installation of it and
 * hold no secret: its name, accent colour, dashboard note, largest upload,
 * SEO defaults, how long the sync change log keeps changes, and where the
 * site starts previews. Importing writes each one directly, as Settings
 * does; how many backups and revisions to keep, email, webhooks, and
 * deploys belong to each installation and stay as they are.
 */
final readonly class ProjectSettingsPart
{
    public const string FILE = 'project/settings.json';

    /** Where each image goes in the package, before its extension. */
    private const array IMAGES = ['logo' => 'project/logo', 'logoDark' => 'project/logo-dark', 'icon' => 'project/icon'];

    public function __construct(
        private ProjectSettingsEditor $project,
        private ProjectSettingsRepository $repository,
        private SyncSettings $sync,
        private PreviewSettings $previews,
    ) {}

    /**
     * The settings as the package carries them, each image (`logo`,
     * `logoDark`, `icon`) by its file in the package or null without it,
     * and `files`, each image's file in the package with where it is on
     * disk.
     *
     * @return array{settings: array<string, mixed>, files: list<array{string, string}>}
     */
    public function export(): array
    {
        $settings = $this->project->get();
        $images = [];
        $files = [];

        foreach (ProjectImage::cases() as $image) {
            $logo = $settings->image($image);
            $images[$image->value] = null;

            if ($logo !== null) {
                $path = self::IMAGES[$image->value] . '.' . pathinfo($logo->file, PATHINFO_EXTENSION);
                $images[$image->value] = $path;
                $files[] = [$path, $this->project->logoPath($logo)];
            }
        }

        return [
            'settings' => [
                'name' => $settings->name,
                'accentColor' => $settings->accentColor,
                'dashboardNote' => $settings->dashboardNote,
                'maxUploadMb' => $settings->maxUploadMb,
                ...$images,
                'seoDefaults' => $this->repository->seoDefaults()->toArray(),
                'syncRetentionDays' => $this->sync->retentionDays(),
                'previewEntryUrl' => $this->previews->entryUrl(),
            ],
            'files' => $files,
        ];
    }

    /**
     * The bytes of each image `$settings` names, null for one it names as
     * none or that the package does not hold; images it leaves out (as
     * packages made before an image existed do) are not listed, and stay
     * as they are.
     *
     * @param  array<mixed>  $settings
     * @return array<string, string|null>
     */
    public static function images(array $settings, PackageReader $reader): array
    {
        $images = [];

        foreach (ProjectImage::cases() as $image) {
            if (array_key_exists($image->value, $settings)) {
                $path = $settings[$image->value];
                $images[$image->value] = is_string($path) && $reader->has($path) ? $reader->contents($path) : null;
            }
        }

        return $images;
    }

    /**
     * The names of the settings importing `$settings` would change, the
     * images by their bytes (see `images()`).
     *
     * @param  array<mixed>  $settings
     * @param  array<string, string|null>  $images
     * @return list<string>
     */
    public function changes(array $settings, array $images): array
    {
        $current = $this->export()['settings'];
        $project = $this->project->get();
        $changed = [];

        foreach (['name', 'accentColor', 'dashboardNote', 'maxUploadMb', 'seoDefaults', 'syncRetentionDays', 'previewEntryUrl'] as $name) {
            if (array_key_exists($name, $settings) && CanonicalJson::encode($settings[$name]) !== CanonicalJson::encode($current[$name])) {
                $changed[] = $name;
            }
        }

        foreach (ProjectImage::cases() as $image) {
            if (! array_key_exists($image->value, $images)) {
                continue;
            }

            $logo = $project->image($image);
            $here = $logo === null ? false : hash_file('sha256', $this->project->logoPath($logo));
            $theirs = $images[$image->value];

            if (($theirs === null ? null : hash('sha256', $theirs)) !== ($here === false ? null : $here)) {
                $changed[] = $image->value;
            }
        }

        return $changed;
    }

    /**
     * Writes the settings a package carries; values this version does not
     * accept keep what is here. `$images` holds the images' bytes (see
     * `images()`), null to have none.
     *
     * @param  array<mixed>  $settings
     * @param  array<string, string|null>  $images
     */
    public function import(array $settings, array $images, string $actorId): void
    {
        $name = is_string($settings['name'] ?? null) ? trim($settings['name']) : '';
        $color = $settings['accentColor'] ?? null;
        $upload = $settings['maxUploadMb'] ?? null;

        $this->project->update(
            $name !== '' && mb_strlen($name) <= ProjectSettings::NAME_MAX_LENGTH ? $name : null,
            $color === null || (is_string($color) && preg_match(ProjectSettings::COLOR_PATTERN, $color) === 1),
            is_string($color) ? $color : null,
            is_int($upload) && $upload >= 1 && $upload <= ProjectSettings::MAX_UPLOAD_MB ? $upload : null,
            null,
            null,
            $actorId,
        );

        if (is_string($settings['dashboardNote'] ?? null) && mb_strlen($settings['dashboardNote']) <= ProjectSettings::NOTE_MAX_LENGTH) {
            $this->project->updateNote($settings['dashboardNote'], $actorId);
        }

        if (is_array($settings['seoDefaults'] ?? null)) {
            $this->repository->saveSeoDefaults(SeoDefaults::fromStored($settings['seoDefaults']), $actorId);
        }

        $days = $settings['syncRetentionDays'] ?? null;

        if (is_int($days) && $days >= 1 && $days <= SyncSettings::MAX_RETENTION_DAYS) {
            $this->sync->saveRetentionDays($days, $actorId);
        }

        $entry = $settings['previewEntryUrl'] ?? null;

        if ($entry === null || (is_string($entry) && PreviewEntry::isValid($entry))) {
            $this->previews->saveEntryUrl($entry, $actorId);
        }

        foreach (ProjectImage::cases() as $image) {
            if (array_key_exists($image->value, $images)) {
                $this->importImage($image, $images[$image->value], $actorId);
            }
        }
    }

    private function importImage(ProjectImage $image, ?string $bytes, string $actorId): void
    {
        if ($bytes === null) {
            if ($this->project->get()->image($image) !== null) {
                $this->project->removeImage($image, $actorId);
            }

            return;
        }

        $type = getimagesizefromstring($bytes)['mime'] ?? '';

        try {
            $this->project->replaceImage($image, $bytes, $type, $actorId);
        } catch (ValidationFailed) {
            // An image this installation refuses leaves its own.
        }
    }
}
