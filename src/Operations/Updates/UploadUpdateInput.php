<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

/**
 * Validated input of `updates.upload`: the uploaded archive, the signed
 * manifest's text, and whether the person accepts that the loaded Pro
 * waits for its next release.
 */
final readonly class UploadUpdateInput
{
    public function __construct(
        public string $upload,
        public string $manifest,
        public bool $acceptPro = false,
    ) {}
}
