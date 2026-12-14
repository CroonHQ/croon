<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

/**
 * Validated input of `assets.move`: the assets, and the folder they go
 * into (null for the root).
 */
final readonly class MoveAssetsInput
{
    /**
     * @param  list<string>  $ids
     */
    public function __construct(
        public array $ids,
        public ?string $folderId,
    ) {}
}
