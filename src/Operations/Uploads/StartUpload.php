<?php

declare(strict_types=1);

namespace Croon\Operations\Uploads;

use Croon\Auth\Permission;
use Croon\Content\UploadedValues;
use Croon\Http\Routes;
use Croon\Media\ChunkedUploads;
use Croon\Media\Upload;
use Croon\Media\UploadLimits;
use Croon\Media\UploadTickets;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Shape;
use Croon\Project\ProjectSettingsRepository;
use Croon\Support\Timestamp;
use Croon\Validation\ValidationFailed;

/**
 * Starts the upload of a file for a client that cannot call
 * `POST /api/admin/uploads` itself: an agent connected over MCP, whose
 * client keeps the access token to itself. It answers what that endpoint
 * answers (`upload`, `chunkBytes`) and, with it, the `url` the chunks go
 * to and a `ticket` that stands for the credentials there, for this upload
 * only and for an hour (`expiresAt`), so the agent sends the file from a
 * shell. The same limits apply as at the endpoint. A file for the media
 * library (`purpose: "media"`, the default) needs `media.manage`, and
 * `assets.create` or `assets.replace` then uses the upload; the values of
 * a record (`purpose: "values"`) need `content.manage`, are at most
 * `UploadedValues::MAX_BYTES`, and `records.create` or `records.update`
 * reads them (`valuesUpload`).
 */
final readonly class StartUpload implements Operation
{
    public function __construct(
        private ChunkedUploads $uploads,
        private UploadLimits $limits,
        private ProjectSettingsRepository $settings,
        private UploadTickets $tickets,
        private string $baseUrl,
    ) {}

    public function name(): string
    {
        return 'uploads.start';
    }

    /**
     * What every upload needs: a file for the media library needs
     * `media.manage` as well, which `execute()` checks once it knows the
     * purpose.
     */
    public function permission(): Permission
    {
        return Permission::ManageContent;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts a chunked upload for the media library, or of record values (`purpose: "values"`), and returns `upload`, `chunkBytes`, `url`, and a one-hour `ticket`. From a shell, POST each piece to `url` as a multipart form (`offset`, `chunk`) with `Authorization: Bearer <ticket>`, then call `assets.create` or pass it as `valuesUpload`; a file at a public HTTPS address goes through `assets.createFromUrl`.',
            Shape::object([
                'name' => Shape::string('Name of the file, as people will read it in the media library.', ChunkedUploads::NAME_MAX_LENGTH),
                'size' => Shape::integer('Size of the file in bytes.', 1),
                'purpose' => Shape::enum('What the file is for: `media` (the default) for the media library, which needs the media permission, or `values`, a JSON object of record values by field API name, as `values` takes them, which needs the content permission and is read once.', [Upload::MEDIA, Upload::VALUES])->optional(),
            ]),
        );
    }

    public function parse(array $input): StartUploadInput
    {
        $name = $input['name'] ?? null;
        $size = $input['size'] ?? null;
        $purpose = $input['purpose'] ?? Upload::MEDIA;
        $errors = [];

        if (! is_string($name) || trim($name) === '') {
            $errors['name'] = $name === null || is_string($name) ? 'required' : 'invalid';
        }

        if (! is_int($size)) {
            $errors['size'] = $size === null ? 'required' : 'invalid';
        }

        if (! in_array($purpose, [Upload::MEDIA, Upload::VALUES], true)) {
            $errors['purpose'] = 'invalid';
        }

        if (! is_string($name) || ! is_int($size) || ! is_string($purpose) || $errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new StartUploadInput($name, $size, $purpose);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof StartUploadInput);

        $values = $input->purpose === Upload::VALUES;

        if (! $values && ! $context->actor->can(Permission::ManageMedia)) {
            throw new OperationDenied('forbidden');
        }

        $maxBytes = $values ? UploadedValues::MAX_BYTES : $this->settings->get()->maxUploadBytes();
        $upload = $this->uploads->start($input->name, $input->size, $context->actor->id, $maxBytes, $input->purpose);
        ['ticket' => $ticket, 'expiresAt' => $expiresAt] = $this->tickets->issue($upload, $context->actor);

        return [
            'upload' => $upload->toArray(),
            'chunkBytes' => $this->limits->chunkBytes,
            'url' => $this->baseUrl . Routes::UPLOADS . '/' . $upload->id,
            'ticket' => $ticket,
            'expiresAt' => Timestamp::format($expiresAt),
        ];
    }
}
