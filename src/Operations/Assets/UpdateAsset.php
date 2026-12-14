<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Media\AssetKind;
use Croon\Media\AssetLibrary;
use Croon\Media\FocalPoint;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Describes an asset (`id`): `alt` and `title` by language (up to 500 and
 * 200 characters; only the languages sent change, and an empty text
 * removes one), and for images `focalPoint`, `{x, y}` from 0 to 1, or null
 * for the centre. Moving the focal point makes its crops again. Answers
 * `asset`.
 */
final readonly class UpdateAsset extends AssetOperation
{
    public function name(): string
    {
        return 'assets.update';
    }

    public function describe(): Description
    {
        return new Description(
            'Describes an asset with alt and title texts by language and, for images, a focal point, and returns the `asset`. Only the languages sent change, and an empty text or null removes one.',
            Shape::object([
                'id' => Shape::uuid('ID of the asset.'),
                'alt' => Shape::map('Alt text by language code, up to 500 characters; languages must be the project\'s.', Shape::string('Alt text in that language.')->nullable())->optional(),
                'title' => Shape::map('Title by language code, up to 200 characters; languages must be the project\'s.', Shape::string('Title in that language.')->nullable())->optional(),
                'focalPoint' => Shape::object([
                    'x' => Shape::number('Horizontal position from 0 (left) to 1 (right).'),
                    'y' => Shape::number('Vertical position from 0 (top) to 1 (bottom).'),
                ], 'Point of an image kept in its crops; null for the centre.')->nullable()->optional(),
            ]),
        );
    }

    public function parse(array $input): UpdateAssetInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        foreach (array_keys($input) as $key) {
            if (! in_array($key, ['id', 'alt', 'title', 'focalPoint'], true)) {
                $errors[(string) $key] = 'unknown';
            }
        }

        $setsFocalPoint = array_key_exists('focalPoint', $input);
        $focalPoint = $setsFocalPoint ? FocalPoint::from($input['focalPoint']) : null;

        if ($setsFocalPoint && $input['focalPoint'] !== null && $focalPoint === null) {
            $errors['focalPoint'] = 'invalid';
        }

        if ($errors !== [] || $id === null) {
            throw new ValidationFailed($errors);
        }

        return new UpdateAssetInput($id, array_intersect_key($input, ['alt' => true, 'title' => true]), $setsFocalPoint, $focalPoint);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UpdateAssetInput);
        $asset = $this->find($input->id);
        $schema = $this->schema->load();
        $errors = [];
        $alt = self::texts($input->texts, 'alt', AssetLibrary::ALT_MAX_LENGTH, $asset->alt, $schema, $errors);
        $title = self::texts($input->texts, 'title', AssetLibrary::TITLE_MAX_LENGTH, $asset->title, $schema, $errors);

        if ($input->setsFocalPoint && $input->focalPoint !== null && $asset->kind !== AssetKind::Image) {
            $errors['focalPoint'] = 'unsupported';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        $updated = $this->library->update($asset, $alt, $title, $input->setsFocalPoint, $input->focalPoint, $context->actor->id);

        return ['asset' => $this->presenter->forEditor($updated)];
    }
}
