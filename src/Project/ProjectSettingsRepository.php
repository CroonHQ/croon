<?php

declare(strict_types=1);

namespace Croon\Project;

use Croon\Database\Connection;
use Croon\Database\SettingsTable;
use Croon\Seo\SeoDefaults;
use Croon\Support\Clock;

/**
 * Reads and writes the project's settings in the `settings` table, one row
 * per setting with who changed it last: those of `ProjectSettings`, and
 * the SEO defaults (`SeoDefaults`), kept as one row. A setting never
 * written, or one a later version no longer accepts, has its default.
 */
final readonly class ProjectSettingsRepository
{
    private const string NAME = 'project.name';

    private const string LOGO = 'project.logo';

    private const string LOGO_DARK = 'project.logoDark';

    private const string ICON = 'project.icon';

    private const string ACCENT_COLOR = 'project.accentColor';

    private const string DASHBOARD_NOTE = 'project.dashboardNote';

    private const string MAX_UPLOAD_MB = 'media.maxUploadMb';

    private const string KEEP_BACKUPS = 'backups.keep';

    private const string KEEP_REVISIONS = 'revisions.keep';

    private const string SEO_DEFAULTS = 'seo.defaults';

    private SettingsTable $table;

    public function __construct(Connection $connection, Clock $clock)
    {
        $this->table = new SettingsTable($connection, $clock);
    }

    public function get(): ProjectSettings
    {
        $values = $this->table->read([self::NAME, self::LOGO, self::LOGO_DARK, self::ICON, self::ACCENT_COLOR, self::DASHBOARD_NOTE, self::MAX_UPLOAD_MB, self::KEEP_BACKUPS, self::KEEP_REVISIONS]);
        $name = $values[self::NAME] ?? null;
        $color = $values[self::ACCENT_COLOR] ?? null;
        $note = $values[self::DASHBOARD_NOTE] ?? null;
        $upload = $values[self::MAX_UPLOAD_MB] ?? null;
        $keep = $values[self::KEEP_BACKUPS] ?? null;
        $revisions = $values[self::KEEP_REVISIONS] ?? null;

        return new ProjectSettings(
            name: is_string($name) && $name !== '' ? $name : ProjectSettings::DEFAULT_NAME,
            logo: Logo::fromStored($values[self::LOGO] ?? null),
            accentColor: is_string($color) && preg_match(ProjectSettings::COLOR_PATTERN, $color) === 1 ? $color : null,
            dashboardNote: is_string($note) ? $note : '',
            maxUploadMb: is_int($upload) && $upload >= 1 && $upload <= ProjectSettings::MAX_UPLOAD_MB ? $upload : ProjectSettings::DEFAULT_MAX_UPLOAD_MB,
            keepBackups: is_int($keep) && $keep >= 1 && $keep <= ProjectSettings::MAX_KEEP_BACKUPS ? $keep : ProjectSettings::DEFAULT_KEEP_BACKUPS,
            keepRevisions: is_int($revisions) && $revisions >= 1 && $revisions <= ProjectSettings::MAX_KEEP_REVISIONS ? $revisions : ProjectSettings::DEFAULT_KEEP_REVISIONS,
            logoDark: Logo::fromStored($values[self::LOGO_DARK] ?? null),
            icon: Logo::fromStored($values[self::ICON] ?? null),
        );
    }

    /**
     * Stores every setting that differs from `$before`, recording who changed it.
     */
    public function save(ProjectSettings $before, ProjectSettings $after, string $actorId): void
    {
        $changes = array_filter([
            self::NAME => [$before->name, $after->name],
            self::LOGO => [$before->logo?->toArray(), $after->logo?->toArray()],
            self::LOGO_DARK => [$before->logoDark?->toArray(), $after->logoDark?->toArray()],
            self::ICON => [$before->icon?->toArray(), $after->icon?->toArray()],
            self::ACCENT_COLOR => [$before->accentColor, $after->accentColor],
            self::DASHBOARD_NOTE => [$before->dashboardNote, $after->dashboardNote],
            self::MAX_UPLOAD_MB => [$before->maxUploadMb, $after->maxUploadMb],
            self::KEEP_BACKUPS => [$before->keepBackups, $after->keepBackups],
            self::KEEP_REVISIONS => [$before->keepRevisions, $after->keepRevisions],
        ], static fn(array $pair): bool => $pair[0] !== $pair[1]);

        foreach ($changes as $name => [, $value]) {
            $this->table->write($name, $value, $actorId);
        }
    }

    public function seoDefaults(): SeoDefaults
    {
        return SeoDefaults::fromStored($this->table->read([self::SEO_DEFAULTS])[self::SEO_DEFAULTS] ?? null);
    }

    public function saveSeoDefaults(SeoDefaults $defaults, string $actorId): void
    {
        $this->table->write(self::SEO_DEFAULTS, $defaults->toArray(), $actorId);
    }
}
