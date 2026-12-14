<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

/**
 * Validated input of `assets.createFromUrl`: the address of the file, the
 * name to give it (null for the one its address ends with), and what
 * `assets.create` takes: whether to keep a file the library already has,
 * the folder to file it in, and whether it is a sample file.
 */
final readonly class CreateAssetFromUrlInput
{
    public function __construct(
        public string $url,
        public ?string $name,
        public bool $allowDuplicate,
        public ?string $folderId = null,
        public bool $sample = false,
    ) {}
}
