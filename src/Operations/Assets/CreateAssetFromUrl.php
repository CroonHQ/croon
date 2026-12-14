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
use Croon\Media\RemoteFiles;
use Croon\Operations\Description;
use Croon\Operations\MasksLoggedInput;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\PreparesAhead;
use Croon\Operations\Shape;
use Croon\Project\ProjectSettingsRepository;
use Croon\Schema\LiveSchema;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;
use Croon\Webhooks\UrlGuard;
use Throwable;

/**
 * Adds the file at a public HTTPS address to the media library: the
 * server downloads it (`RemoteFiles`, before the transaction begins) and
 * it becomes an asset as a finished upload does in `assets.create`, with
 * the same limits and checks. It is how a client that cannot send a file,
 * such as an agent in a conversation, adds one. `name` is the name people
 * read, the end of the address without it; `allowDuplicate`, `folder`,
 * and `sample` are those of `assets.create`. What is wrong with the
 * address or the file it answers is an error of `url`. The operation log
 * keeps the address without its credentials and query, which may hold a
 * key. Answers `asset`.
 */
final readonly class CreateAssetFromUrl extends AssetOperation implements MasksLoggedInput, PreparesAhead
{
    public function __construct(
        AssetRepository $assets,
        AssetLibrary $library,
        ChunkedUploads $uploads,
        AssetPresenter $presenter,
        AssetUsage $usage,
        LiveSchema $schema,
        AssetFolders $folders,
        private RemoteFiles $remote,
        private ProjectSettingsRepository $settings,
        private Environment $environment,
    ) {
        parent::__construct($assets, $library, $uploads, $presenter, $usage, $schema, $folders);
    }

    public function name(): string
    {
        return 'assets.createFromUrl';
    }

    public function describe(): Description
    {
        return new Description(
            sprintf('Downloads the file at a public HTTPS address into the media library and returns the `asset`, for a file that is already online; it must arrive within %d seconds and fit the project\'s upload limit. A file the library already has is refused as a 409 `duplicate` with its `assetId`, unless `allowDuplicate` is true.', RemoteFiles::TIMEOUT_SECONDS),
            Shape::object([
                'url' => Shape::string('HTTPS address of the file, reachable from the public internet without signing in.', UrlGuard::MAX_LENGTH),
                'name' => Shape::string('Name of the file, as people will read it in the media library. The end of the address when left out.', ChunkedUploads::NAME_MAX_LENGTH)->optional(),
                'allowDuplicate' => Shape::boolean('True to keep a file the library already has as another asset. False by default.')->optional(),
                'folder' => Shape::uuid('ID of the folder to file it in; null or left out for the root.')->nullable()->optional(),
                'sample' => Shape::boolean('True to mark the file as sample content, which `samples.delete` removes once nothing uses it: set it on every file added only to try the site with. Development only. False by default.')->optional(),
            ]),
        );
    }

    public function parse(array $input): CreateAssetFromUrlInput
    {
        $reader = new Input($input);
        $url = $reader->text('url', UrlGuard::MAX_LENGTH);
        $name = $reader->optionalText('name', ChunkedUploads::NAME_MAX_LENGTH);
        $allowDuplicate = $reader->bool('allowDuplicate');
        $sample = $reader->bool('sample');
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        $folderId = self::folderKey($input, 'folder', $errors);

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new CreateAssetFromUrlInput($url, $name === '' ? null : $name, $allowDuplicate, $folderId, $sample);
    }

    public function loggedInput(array $input): array
    {
        if (is_string($input['url'] ?? null)) {
            $input['url'] = self::withoutSecrets($input['url']);
        }

        return $input;
    }

    /**
     * An address as the operation log keeps it: where the file is, without
     * the credentials, query, or fragment it was asked with; `…` for one
     * that cannot be read.
     */
    private static function withoutSecrets(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '…';
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
    }

    public function prepare(object $input, OperationContext $context): CreateAssetInput
    {
        assert($input instanceof CreateAssetFromUrlInput);

        if ($input->sample && $this->environment !== Environment::Development) {
            throw new OperationDenied('development_only');
        }

        $upload = $this->remote->fetch($input->url, $input->name, $context->actor->id, $this->settings->get()->maxUploadBytes());

        return new CreateAssetInput($upload->id, $input->allowDuplicate, $input->folderId, sample: $input->sample);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof CreateAssetInput);

        $upload = $this->upload($input->upload, $context);

        try {
            $asset = $this->library->create($upload, $context->actor->id, $input->allowDuplicate, $this->folders->existing($input->folderId), sample: $input->sample);
        } catch (Throwable $exception) {
            // Nobody else knows of the download: a refused one is not kept.
            $this->uploads->remove($upload);

            // What the library says of an upload, it says here of the address.
            throw $exception instanceof ValidationFailed && isset($exception->errors['upload'])
                ? new ValidationFailed(['url' => $exception->errors['upload']])
                : $exception;
        }

        return ['asset' => $this->presenter->forEditor($asset)];
    }
}
