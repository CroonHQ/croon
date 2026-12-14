<?php

declare(strict_types=1);

namespace Croon\Operations\Assets;

use Croon\Config\Environment;
use Croon\Media\AssetFolders;
use Croon\Media\AssetLibrary;
use Croon\Media\AssetPresenter;
use Croon\Media\AssetRepository;
use Croon\Media\AssetUsage;
use Croon\Media\ChunkedUploads;
use Croon\Media\Upload;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Adds a finished upload (`upload`, from `POST /api/admin/uploads` or
 * `uploads.start`) to the media library, filed in `folder` (the root when
 * null, left out, or a folder deleted while the file was uploading). Its
 * type is detected from its content; a file the library already has
 * answers 409 `duplicate` with that `assetId`, unless `allowDuplicate` is
 * true. `copy` is another finished upload, a reduced working copy of an
 * image too large for the server to process (`WorkingCopies`). `sample:
 * true` marks it as a sample file, which `samples.delete` removes once
 * nothing uses it: in development only (`development_only` elsewhere),
 * as sample records. Answers `asset`.
 */
final readonly class CreateAsset extends AssetOperation
{
    public function __construct(
        AssetRepository $assets,
        AssetLibrary $library,
        ChunkedUploads $uploads,
        AssetPresenter $presenter,
        AssetUsage $usage,
        LiveSchema $schema,
        AssetFolders $folders,
        private Environment $environment,
    ) {
        parent::__construct($assets, $library, $uploads, $presenter, $usage, $schema, $folders);
    }

    public function name(): string
    {
        return 'assets.create';
    }

    public function describe(): Description
    {
        return new Description(
            'Adds a finished upload to the media library and returns the `asset`. A file the library already has is refused as a 409 `duplicate` with its `assetId`, unless `allowDuplicate` is true.',
            Shape::object([
                'upload' => Shape::string('ID of the finished upload started for the media library, with `uploads.start` or at the upload endpoint.'),
                'allowDuplicate' => Shape::boolean('True to keep a file the library already has as another asset. False by default.')->optional(),
                'folder' => Shape::uuid('ID of the folder to file it in; null or left out for the root.')->nullable()->optional(),
                'copy' => Shape::string('ID of a second finished upload holding a reduced working copy of an image too large for the server to process.')->nullable()->optional(),
                'sample' => Shape::boolean('True to mark the file as sample content, which `samples.delete` removes once nothing uses it: set it on every file uploaded only to try the site with. Development only. False by default.')->optional(),
            ]),
        );
    }

    public function parse(array $input): CreateAssetInput
    {
        $reader = new Input($input);
        $upload = $reader->matching('upload', '/^' . Upload::ID_PATTERN . '$/D');
        $allowDuplicate = $reader->bool('allowDuplicate');
        $sample = $reader->bool('sample');
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        $folderId = self::folderKey($input, 'folder', $errors);
        $copy = self::copyKey($input, $errors);

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new CreateAssetInput($upload, $allowDuplicate, $folderId, $copy, $sample);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof CreateAssetInput);

        if ($input->sample && $this->environment !== Environment::Development) {
            throw new OperationDenied('development_only');
        }

        $asset = $this->library->create(
            $this->upload($input->upload, $context),
            $context->actor->id,
            $input->allowDuplicate,
            $this->folders->existing($input->folderId),
            $this->copyUpload($input->copy, $context),
            $input->sample,
        );

        return ['asset' => $this->presenter->forEditor($asset)];
    }
}
