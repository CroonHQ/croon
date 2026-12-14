<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Deletes an asset (`id`) and its files, unless a record uses it in its
 * draft or published version, or the SEO defaults use it: then 409
 * `in_use`, with `usage` as `assets.usage` answers it (records of models
 * the actor cannot read are counted in no list, but still keep the
 * asset).
 */
final readonly class DeleteAsset extends AssetOperation implements Destructive
{
    public function name(): string
    {
        return 'assets.delete';
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes an asset and its files. It is refused as a 409 `in_use`, with where it is used, while a record or the SEO defaults use it.',
            Shape::object([
                'id' => Shape::uuid('ID of the asset.'),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof AssetIdInput);

        return sprintf('delete the asset “%s” and its files', $this->find($input->id)->name);
    }

    public function parse(array $input): AssetIdInput
    {
        return self::assetId($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof AssetIdInput);
        $asset = $this->find($input->id);

        if ($this->usage->find($asset->id, $this->schema->load(), 1)['total'] > 0 || $this->usage->settings($asset->id) !== []) {
            throw new OperationConflict('in_use', ['usage' => $this->usageOf($asset, $context)]);
        }

        $this->library->delete($asset);

        return ['deleted' => true];
    }
}
