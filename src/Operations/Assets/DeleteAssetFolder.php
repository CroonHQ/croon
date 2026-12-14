<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Deletes a folder of the media library (`id`) without losing anything:
 * its assets and subfolders move up to its parent (the root for a top
 * folder), and a subfolder whose name is taken there gets a number
 * (`Logos (2)`). Answers `deleted` and how many `assets` and `folders`
 * moved (`moved`).
 */
final readonly class DeleteAssetFolder extends AssetOperation implements Destructive
{
    public function name(): string
    {
        return 'assetFolders.delete';
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes a folder of the media library without losing anything: its assets and subfolders move up to its parent. Returns `deleted` and how many `assets` and `folders` moved.',
            Shape::object([
                'id' => Shape::uuid('ID of the folder.'),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof AssetIdInput);
        $folder = $this->findFolder($input->id);
        $counts = $this->presentFolder($folder);
        $assets = is_int($counts['assets'] ?? null) ? $counts['assets'] : 0;
        $folders = is_int($counts['folders'] ?? null) ? $counts['folders'] : 0;
        $kept = array_filter([
            $assets === 0 ? null : sprintf('%d %s', $assets, $assets === 1 ? 'asset' : 'assets'),
            $folders === 0 ? null : sprintf('%d %s', $folders, $folders === 1 ? 'subfolder' : 'subfolders'),
        ]);

        return sprintf('delete the folder “%s”', $folder->name) . ($kept === [] ? '' : sprintf(' and move its %s up to its parent', implode(' and ', $kept)));
    }

    public function parse(array $input): AssetIdInput
    {
        return self::assetId($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof AssetIdInput);

        return ['deleted' => true, 'moved' => $this->folders->delete($this->findFolder($input->id), $context->actor->id)];
    }
}
