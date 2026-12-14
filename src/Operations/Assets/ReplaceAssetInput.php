<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

/**
 * Validated input of `assets.replace`: the asset, the finished upload
 * that replaces its file, and the upload of its working copy, if any.
 */
final readonly class ReplaceAssetInput
{
    public function __construct(
        public string $id,
        public string $upload,
        public ?string $copy = null,
    ) {}
}
