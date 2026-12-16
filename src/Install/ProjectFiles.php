<?php

declare(strict_types=1);

namespace Croon\Install;

use Croon\Paths;
use Croon\Schema\SchemaFiles;
use Croon\Schema\Seeders\SeederFiles;

/**
 * What `schema/` already holds before the installation exists, such as a
 * project's structure that a deployment copied with the code: whether there
 * is one, and how many models and records of initial data (seeders) its
 * files hold. The installer tells it to the person instead of offering a
 * starting point the files already decide, and the example project needs
 * the folder to be empty.
 */
final readonly class ProjectFiles
{
    public function __construct(private Paths $paths) {}

    /**
     * Whether the folder has a project's structure: its `project.json` or
     * any model file.
     */
    public function exists(): bool
    {
        return is_file($this->paths->schema(SchemaFiles::PROJECT_FILE)) || $this->models() > 0;
    }

    public function models(): int
    {
        return count(glob($this->paths->schema('models/*.json')) ?: []);
    }

    /**
     * The records of initial data: one seeder file each.
     */
    public function records(): int
    {
        $files = glob($this->paths->schema(SeederFiles::FOLDER . '/*/*.json')) ?: [];

        return count(array_filter($files, static fn(string $file): bool => basename(dirname($file)) !== SeederFiles::ASSETS));
    }

    /**
     * What the installer reports, or null when the folder holds no project.
     *
     * @return array{models: int, records: int}|null
     */
    public function summary(): ?array
    {
        return $this->exists() ? ['models' => $this->models(), 'records' => $this->records()] : null;
    }
}
