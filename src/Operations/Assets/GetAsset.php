<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * One asset of the media library (`id`), as `assets.list` presents it.
 */
final readonly class GetAsset extends AssetOperation
{
    public function name(): string
    {
        return 'assets.get';
    }

    public function permission(): Permission
    {
        return Permission::ManageContent;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Returns one asset of the media library as `assets.list` presents it.',
            Shape::object([
                'id' => Shape::uuid('ID of the asset.'),
            ]),
        );
    }

    public function parse(array $input): AssetIdInput
    {
        return self::assetId($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof AssetIdInput);

        return ['asset' => $this->presenter->forEditor($this->find($input->id))];
    }
}
