<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

/**
 * Validated input of `backups.create`: whether to include the media library.
 */
final readonly class CreateBackupInput
{
    public function __construct(public bool $media) {}
}
