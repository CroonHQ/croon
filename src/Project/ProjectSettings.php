<?php

declare(strict_types=1);

namespace Croon\Project;

/**
 * Settings of the project as a whole, kept in the database so they change
 * with the structure locked: its name and logos (on the sign-in screen and
 * in the sidebar, one for the dark theme if the logo does not suit it),
 * its icon (the browser tab's), its accent colour (null for the panel's own), a note to
 * its team in Markdown on the dashboard, the largest file the media
 * library accepts, in megabytes, how many backups to keep, and how many
 * revisions each record keeps. Never the environment or schema editing,
 * which only `config.php` sets.
 */
final readonly class ProjectSettings
{
    public const string DEFAULT_NAME = 'Croon';

    public const int NAME_MAX_LENGTH = 60;

    public const int NOTE_MAX_LENGTH = 10_000;

    public const string COLOR_PATTERN = '/^#[0-9a-f]{6}$/D';

    public const int DEFAULT_MAX_UPLOAD_MB = 64;

    /** Uploads go in chunks, so PHP's limits do not apply; disk space does. */
    public const int MAX_UPLOAD_MB = 2048;

    public const int DEFAULT_KEEP_BACKUPS = 5;

    /** Each backup may be as large as the media library: a bound on the disk they take. */
    public const int MAX_KEEP_BACKUPS = 50;

    public const int DEFAULT_KEEP_REVISIONS = 50;

    /** Each revision is a copy of the record's draft: a bound on what history takes. */
    public const int MAX_KEEP_REVISIONS = 500;

    public function __construct(
        public string $name = self::DEFAULT_NAME,
        public ?Logo $logo = null,
        public ?string $accentColor = null,
        public string $dashboardNote = '',
        public int $maxUploadMb = self::DEFAULT_MAX_UPLOAD_MB,
        public int $keepBackups = self::DEFAULT_KEEP_BACKUPS,
        public int $keepRevisions = self::DEFAULT_KEEP_REVISIONS,
        public ?Logo $logoDark = null,
        public ?Logo $icon = null,
    ) {}

    public function image(ProjectImage $image): ?Logo
    {
        return match ($image) {
            ProjectImage::Logo => $this->logo,
            ProjectImage::LogoDark => $this->logoDark,
            ProjectImage::Icon => $this->icon,
        };
    }

    /** The same settings with `$image` replaced, or removed with null. */
    public function withImage(ProjectImage $image, ?Logo $logo): self
    {
        return new self(
            $this->name,
            $image === ProjectImage::Logo ? $logo : $this->logo,
            $this->accentColor,
            $this->dashboardNote,
            $this->maxUploadMb,
            $this->keepBackups,
            $this->keepRevisions,
            $image === ProjectImage::LogoDark ? $logo : $this->logoDark,
            $image === ProjectImage::Icon ? $logo : $this->icon,
        );
    }

    /**
     * The images set, to keep their files.
     *
     * @return list<Logo>
     */
    public function images(): array
    {
        return array_values(array_filter([$this->logo, $this->logoDark, $this->icon]));
    }

    public function maxUploadBytes(): int
    {
        return $this->maxUploadMb * 1_048_576;
    }

    /**
     * What the sign-in screen shows before anyone signs in: nothing more
     * than a visitor of the page sees once it loads.
     *
     * @return array{name: string, logo: array{file: string, width: int, height: int}|null, logoDark: array{file: string, width: int, height: int}|null, icon: array{file: string, width: int, height: int}|null, accentColor: string|null}
     */
    public function toPublicArray(): array
    {
        return ['name' => $this->name, 'logo' => $this->logo?->toArray(), 'logoDark' => $this->logoDark?->toArray(), 'icon' => $this->icon?->toArray(), 'accentColor' => $this->accentColor];
    }

    /**
     * @return array{name: string, logo: array{file: string, width: int, height: int}|null, logoDark: array{file: string, width: int, height: int}|null, icon: array{file: string, width: int, height: int}|null, accentColor: string|null, dashboardNote: string, maxUploadMb: int, keepBackups: int, keepRevisions: int}
     */
    public function toArray(): array
    {
        return [...$this->toPublicArray(), 'dashboardNote' => $this->dashboardNote, 'maxUploadMb' => $this->maxUploadMb, 'keepBackups' => $this->keepBackups, 'keepRevisions' => $this->keepRevisions];
    }
}
