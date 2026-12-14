<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Media\FocalPoint;

/**
 * Validated input of `assets.update`: the asset, the raw texts to apply
 * once the project's languages are known, and the focal point, which
 * changes only when `setsFocalPoint`.
 */
final readonly class UpdateAssetInput
{
    /**
     * @param  array<mixed>  $texts  `alt` and `title`, when sent
     */
    public function __construct(
        public string $id,
        public array $texts,
        public bool $setsFocalPoint,
        public ?FocalPoint $focalPoint,
    ) {}
}
