<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Puts a folder of the media library (`id`), with everything in it, inside
 * another (`parentId`), or at the top with `parentId: null`. Never inside
 * itself or one of its subfolders (`parentId: inside_itself`), deeper than
 * three levels with its subfolders (`parentId: too_deep`), or beside a
 * folder of the same name (`name: taken`). Its assets keep their URLs.
 * Answers `folder`.
 */
final readonly class MoveAssetFolder extends AssetOperation
{
    public function name(): string
    {
        return 'assetFolders.move';
    }

    public function describe(): Description
    {
        return new Description(
            'Puts a media library folder, with everything in it, inside another or at the top, and returns the `folder`. Never inside itself, deeper than three levels, or beside a folder of the same name.',
            Shape::object([
                'id' => Shape::uuid('ID of the folder.'),
                'parentId' => Shape::uuid('ID of the new parent folder; null for the top of the library.')->nullable(),
            ]),
        );
    }

    public function parse(array $input): AssetFolderInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        $absent = false;
        $parentId = self::folderKey($input, 'parentId', $errors, $absent);

        if ($absent) {
            $errors['parentId'] = 'required';
        }

        if ($errors !== [] || $id === null) {
            throw new ValidationFailed($errors);
        }

        return new AssetFolderInput($id, '', $parentId);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof AssetFolderInput && $input->id !== null);
        $folder = $this->folders->move($this->findFolder($input->id), $input->parentId, $context->actor->id);

        return ['folder' => $this->presentFolder($folder)];
    }
}
