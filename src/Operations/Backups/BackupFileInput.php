<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

/**
 * Validated input of the operations that name a finished backup (`file`).
 */
final readonly class BackupFileInput
{
    public function __construct(public string $file) {}
}
