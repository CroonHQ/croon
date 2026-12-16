<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

use Croon\Media\ChunkedUploads;
use Croon\Media\Upload;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Update\ReleaseInstaller;
use Croon\Update\ReleaseSignature;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Starts installing a release whose archive was uploaded in chunks
 * (`upload`, as media files are) with its signed manifest (`manifest`, the
 * file's text), for servers that cannot reach the release feed. Both are
 * verified exactly as a download is, and one that leaves the loaded Pro
 * behind needs `acceptPro` and a Pro offered for it, as for
 * `updates.start`; a refusal keeps the upload, to send again with it. Then
 * `updates.run` and `updates.confirm` continue as for `updates.start`.
 */
final readonly class UploadUpdate extends UpdateOperation
{
    public function __construct(
        private ChunkedUploads $uploads,
        private ReleaseInstaller $installer,
    ) {}

    public function name(): string
    {
        return 'updates.upload';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts installing a release whose archive was uploaded in chunks, for servers that cannot reach the release feed. Refused with `updates_by_deployment`. Both archive and signed manifest are verified; `updates.run` and `updates.confirm` follow as for `updates.start`, as do `pro_needs_update` and `pro_unsupported`; the upload stays to be sent again with `acceptPro`.',
            Shape::object([
                'upload' => Shape::string('ID of the completed chunked upload of the release archive.'),
                'manifest' => Shape::string('Text of the signed release manifest file.'),
                'acceptPro' => Shape::boolean(UpdateOperation::ACCEPT_PRO)->optional(),
            ]),
        );
    }

    public function parse(array $input): UploadUpdateInput
    {
        $reader = new Input($input);
        $upload = $reader->matching('upload', '/^' . Upload::ID_PATTERN . '$/D');
        $acceptPro = $reader->bool('acceptPro');
        $manifest = $input['manifest'] ?? null;
        $errors = [];

        if (! is_string($manifest) || $manifest === '') {
            $errors['manifest'] = 'required';
        } elseif (strlen($manifest) > ReleaseSignature::MAX_BYTES) {
            $errors['manifest'] = 'too_long';
        }

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors += $exception->errors;
        }

        if ($errors !== [] || ! is_string($manifest)) {
            throw new ValidationFailed($errors);
        }

        return new UploadUpdateInput($upload, $manifest, $acceptPro);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UploadUpdateInput);
        $this->installer->requireUpdatable();
        $upload = $this->uploads->find($input->upload, $context->actor->id);

        if ($upload === null || ! $upload->isComplete()) {
            throw new ValidationFailed(['upload' => $upload === null ? 'not_found' : 'incomplete']);
        }

        $job = $this->installer->startFromUpload($this->uploads->path($upload), $input->manifest, $context->actor->id, $input->acceptPro);
        $this->uploads->remove($upload);

        return ['job' => $job->toArray()];
    }
}
