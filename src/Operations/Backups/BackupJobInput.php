<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

/**
 * Validated input of the operations that name a backup job (`id`).
 */
final readonly class BackupJobInput
{
    public function __construct(public string $id) {}
}
