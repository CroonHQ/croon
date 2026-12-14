<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

/**
 * Validated input of operations on one asset: its `id`.
 */
final readonly class AssetIdInput
{
    public function __construct(public string $id) {}
}
