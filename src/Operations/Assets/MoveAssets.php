<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Media\AssetQuery;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Support\Lists;
use Croon\Validation\ValidationFailed;

/**
 * Files assets (`ids`, 1–100) in a folder (`folder`), or in the root with
 * `folder: null`. Their files and URLs stay as they are. An asset that does
 * not exist is `ids: unknown`, and then nothing moves; a folder deleted in
 * the meantime (or that never existed) files them in the root. Answers
 * `moved`, how many, and `folder`, where they went.
 */
final readonly class MoveAssets extends AssetOperation
{
    public function name(): string
    {
        return 'assets.move';
    }

    public function describe(): Description
    {
        return new Description(
            'Files assets in a folder, or in the root, without changing their files or URLs. If any asset does not exist, nothing moves. Returns `moved`, how many, and the `folder` they went to.',
            Shape::object([
                'ids' => Shape::list('The assets to move, 1 to 100.', Shape::uuid('ID of an asset.')),
                'folder' => Shape::uuid('ID of the folder to file them in; null for the root.')->nullable(),
            ]),
        );
    }

    public function parse(array $input): MoveAssetsInput
    {
        $errors = [];
        $ids = Lists::uniqueStrings($input['ids'] ?? null);
        $absent = false;
        $folderId = self::folderKey($input, 'folder', $errors, $absent);

        if ($ids === null || $ids === [] || count($ids) > AssetQuery::MAX_LIMIT) {
            $errors['ids'] = 'invalid';
        }

        if ($absent) {
            $errors['folder'] = 'required';
        }

        if ($errors !== [] || $ids === null) {
            throw new ValidationFailed($errors);
        }

        return new MoveAssetsInput($ids, $folderId);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof MoveAssetsInput);

        if (count($this->assets->findMany($input->ids)) !== count($input->ids)) {
            throw new ValidationFailed(['ids' => 'unknown']);
        }

        $folderId = $this->folders->existing($input->folderId);
        $this->assets->moveTo($input->ids, $folderId);

        return ['moved' => count($input->ids), 'folder' => $folderId];
    }
}
