<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

/**
 * Validated input of `assets.create`: the finished upload, whether to
 * keep a file the library already has as another asset, the folder to
 * file it in (null for the root), the upload of its working copy, if any,
 * and whether it is a sample file.
 */
final readonly class CreateAssetInput
{
    public function __construct(
        public string $upload,
        public bool $allowDuplicate,
        public ?string $folderId = null,
        public ?string $copy = null,
        public bool $sample = false,
    ) {}
}
