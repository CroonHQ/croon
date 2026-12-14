<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

/**
 * Validated input of the operations on asset folders: the folder (`id`,
 * null when creating one), its `name` (empty when it does not change),
 * and its parent (`parentId`, null for the top).
 */
final readonly class AssetFolderInput
{
    public function __construct(
        public ?string $id,
        public string $name,
        public ?string $parentId,
    ) {}
}
