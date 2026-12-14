<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\ValidationFailed;

/**
 * Creates a folder in the media library: `name` (up to 100 characters,
 * without slashes, unique among its siblings ignoring case), inside
 * `parentId`, or at the top when it is null or left out, at most three
 * levels deep (`parentId: too_deep`). Answers `folder`.
 */
final readonly class CreateAssetFolder extends AssetOperation
{
    public function name(): string
    {
        return 'assetFolders.create';
    }

    public function describe(): Description
    {
        return new Description(
            'Creates a folder in the media library, at most three levels deep, and returns the `folder`. Its name must be unique among its siblings, ignoring case.',
            Shape::object([
                'name' => Shape::string('Name of the folder, without slashes.', maxLength: 100),
                'parentId' => Shape::uuid('ID of the parent folder; null or left out for the top of the library.')->nullable()->optional(),
            ]),
        );
    }

    public function parse(array $input): AssetFolderInput
    {
        $errors = [];
        $parentId = self::folderKey($input, 'parentId', $errors);
        $name = $input['name'] ?? '';

        if (! is_string($name)) {
            $errors['name'] = 'invalid';
        }

        if ($errors !== [] || ! is_string($name)) {
            throw new ValidationFailed($errors);
        }

        return new AssetFolderInput(null, $name, $parentId);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof AssetFolderInput);

        return ['folder' => $this->presentFolder($this->folders->create($input->name, $input->parentId, $context->actor->id))];
    }
}
