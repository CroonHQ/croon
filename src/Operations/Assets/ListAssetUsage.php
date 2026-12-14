<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Where an asset (`id`) is used: the records whose fields hold it, in
 * their draft or published version, most recently changed first (at most
 * 50, `links`, each `{record, modelId}`), and how many (`total`),
 * counting only records of models the actor reads; and the project
 * settings that use it (`settings`, such as `seo.favicon`).
 */
final readonly class ListAssetUsage extends AssetOperation
{
    public function name(): string
    {
        return 'assets.usage';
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
            'Lists where an asset is used: the records that hold it (at most 50, among models the actor reads), their `total`, and the project `settings` that use it.',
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

        return $this->usageOf($this->find($input->id), $context);
    }
}
