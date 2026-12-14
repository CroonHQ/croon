<?php

declare(strict_types=1);

namespace Croon\Project;

use Croon\Validation\ValidationFailed;

/**
 * Changes the project's settings: name, accent colour, the largest upload,
 * and the backups to keep; its logos and icon; and the dashboard note. A
 * replaced image's file stays until a later image change cleans up
 * (`LogoFiles::removeUnused`), so a change that rolls back never leaves a
 * stored image without its file. Who may change what is decided by the
 * operations that call it.
 */
final readonly class ProjectSettingsEditor
{
    public function __construct(
        private ProjectSettingsRepository $settings,
        private LogoFiles $logos,
    ) {}

    public function get(): ProjectSettings
    {
        return $this->settings->get();
    }

    /**
     * @param  string|null  $name  null keeps the current name
     * @param  bool  $setsAccentColor  whether `$accentColor` applies; null means the panel's own
     * @param  int|null  $maxUploadMb  null keeps the current limit
     * @param  int|null  $keepBackups  null keeps the current number
     */
    public function update(?string $name, bool $setsAccentColor, ?string $accentColor, ?int $maxUploadMb, ?int $keepBackups, ?int $keepRevisions, string $actorId): ProjectSettings
    {
        $before = $this->settings->get();

        return $this->save($before, new ProjectSettings(
            $name ?? $before->name,
            $before->logo,
            $setsAccentColor ? $accentColor : $before->accentColor,
            $before->dashboardNote,
            $maxUploadMb ?? $before->maxUploadMb,
            $keepBackups ?? $before->keepBackups,
            $keepRevisions ?? $before->keepRevisions,
            $before->logoDark,
            $before->icon,
        ), $actorId);
    }

    /**
     * @param  string  $type  the media type the client declares
     *
     * @throws ValidationFailed when the image is not accepted
     */
    public function replaceImage(ProjectImage $image, string $bytes, string $type, string $actorId): ProjectSettings
    {
        $before = $this->settings->get();
        $this->logos->removeUnused($before->images());

        return $this->save($before, $before->withImage($image, $this->logos->store($bytes, $type, $image)), $actorId);
    }

    public function removeImage(ProjectImage $image, string $actorId): ProjectSettings
    {
        $before = $this->settings->get();
        $this->logos->removeUnused($before->images());

        return $this->save($before, $before->withImage($image, null), $actorId);
    }

    public function updateNote(string $note, string $actorId): ProjectSettings
    {
        $before = $this->settings->get();

        return $this->save($before, new ProjectSettings($before->name, $before->logo, $before->accentColor, $note, $before->maxUploadMb, $before->keepBackups, $before->keepRevisions, $before->logoDark, $before->icon), $actorId);
    }

    /** The current logo or icon whose file is `$file`, if it is stored; null otherwise. */
    public function currentLogo(string $file): ?Logo
    {
        foreach ($this->settings->get()->images() as $logo) {
            if ($logo->file === $file && is_file($this->logos->path($logo))) {
                return $logo;
            }
        }

        return null;
    }

    public function logoPath(Logo $logo): string
    {
        return $this->logos->path($logo);
    }

    private function save(ProjectSettings $before, ProjectSettings $after, string $actorId): ProjectSettings
    {
        $this->settings->save($before, $after, $actorId);

        return $after;
    }
}
