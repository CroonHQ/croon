<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

/**
 * Validated input of `backups.upload`: the finished chunked upload.
 */
final readonly class UploadBackupInput
{
    public function __construct(public string $upload) {}
}
