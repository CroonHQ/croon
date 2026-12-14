<?php

declare(strict_types=1);

namespace Croon\Operations\Project;

/**
 * Validated input of `project.settings.update`: a null name, upload limit,
 * or number of backups or revisions to keep leaves it as it is; the accent colour
 * changes only when `setsAccentColor`.
 */
final readonly class UpdateProjectSettingsInput
{
    public function __construct(
        public ?string $name,
        public bool $setsAccentColor,
        public ?string $accentColor,
        public ?int $maxUploadMb = null,
        public ?int $keepBackups = null,
        public ?int $keepRevisions = null,
    ) {}
}
