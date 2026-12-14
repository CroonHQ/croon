<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Media\Upload;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Seo\IconRules;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Replaces an asset's file (`id`) with a finished upload (`upload`) of the
 * same kind (`upload: kind_mismatch` otherwise), keeping its ID, texts,
 * and focal point, so records using it show the new file. Its URLs change
 * (their revision, and the name when the new file's differs). An asset
 * the SEO defaults use as the favicon is replaced only by a PNG or a
 * square SVG, and as the iPhone icon only by a square PNG of at least 180
 * pixels (`upload: unsupported_type`, `not_square`, or `too_small`); and
 * one used as a sharing image (in the SEO defaults or a record's SEO
 * field, as social networks do not show SVGs) or held by a record in a
 * media or gallery field that refuses SVGs (`svg: false`, blocks
 * included) never by an SVG (`upload: unsupported_type`;
 * `AssetUsage::refusedTypes`), nor one held where a field takes only some
 * extensions by a file with another (`upload: extension_not_allowed`;
 * `AssetUsage::allowedExtensions`). `copy` is as in `assets.create`. Answers
 * `asset`.
 */
final readonly class ReplaceAsset extends AssetOperation
{
    public function name(): string
    {
        return 'assets.replace';
    }

    public function describe(): Description
    {
        return new Description(
            'Replaces an asset\'s file with a finished upload of the same kind, keeping its ID, texts, and focal point, and returns the `asset`. Its URLs change, and an asset used as a favicon, icon, or sharing image only accepts the types those places allow.',
            Shape::object([
                'id' => Shape::uuid('ID of the asset.'),
                'upload' => Shape::string('ID of the finished upload started for the media library.'),
                'copy' => Shape::string('ID of a second finished upload holding a reduced working copy of an image too large for the server to process.')->nullable()->optional(),
            ]),
        );
    }

    public function parse(array $input): ReplaceAssetInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $upload = $reader->matching('upload', '/^' . Upload::ID_PATTERN . '$/D');
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        $copy = self::copyKey($input, $errors);

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new ReplaceAssetInput((string) $id, $upload, $copy);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ReplaceAssetInput);
        $asset = $this->find($input->id);
        $schema = $this->schema->load();
        $refused = $this->usage->refusedTypes($asset->id, $schema);
        $extensions = $this->usage->allowedExtensions($asset, $schema);
        $asset = $this->library->replace(
            $asset,
            $this->upload($input->upload, $context),
            $context->actor->id,
            IconRules::forPlaces($this->usage->seoPlaces($asset->id)),
            $refused,
            $this->copyUpload($input->copy, $context),
            $extensions,
        );

        return ['asset' => $this->presenter->forEditor($asset)];
    }
}
