<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Auth\Permission;
use Croon\Media\AssetFolders;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Every folder of the media library in tree order (`folders`, each with
 * `id`, `parentId`, `name`, `path`, `depth`, and how many `assets` and
 * `folders` it holds directly), and how deep they may nest (`maxDepth`).
 */
final readonly class ListAssetFolders extends AssetOperation
{
    public function name(): string
    {
        return 'assetFolders.list';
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
            'Lists every folder of the media library in tree order, with how many assets and subfolders each holds, and how deep folders may nest (`maxDepth`).',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return ['folders' => $this->folders->describe(), 'maxDepth' => AssetFolders::MAX_DEPTH];
    }
}
