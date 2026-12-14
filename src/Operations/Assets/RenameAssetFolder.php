<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Renames a folder of the media library (`id`) to `name`, by the rules of
 * `assetFolders.create`. Answers `folder`.
 */
final readonly class RenameAssetFolder extends AssetOperation
{
    public function name(): string
    {
        return 'assetFolders.rename';
    }

    public function describe(): Description
    {
        return new Description(
            'Renames a media library folder by the rules of `assetFolders.create` and returns the `folder`.',
            Shape::object([
                'id' => Shape::uuid('ID of the folder.'),
                'name' => Shape::string('New name of the folder, without slashes.', maxLength: 100),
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

        $name = $input['name'] ?? '';

        if (! is_string($name)) {
            $errors['name'] = 'invalid';
        }

        if ($errors !== [] || $id === null || ! is_string($name)) {
            throw new ValidationFailed($errors);
        }

        return new AssetFolderInput($id, $name, null);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof AssetFolderInput && $input->id !== null);
        $folder = $this->folders->rename($this->findFolder($input->id), $input->name, $context->actor->id);

        return ['folder' => $this->presentFolder($folder)];
    }
}
