<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Validation\ValidationFailed;

/**
 * Judges and stores the working copies browsers send with images too large
 * for the server to process. Nothing the client says about a copy is
 * believed: its type and size are read from its content, and it must be a
 * smaller version of the original's picture that the server can process.
 * Its metadata goes as for any upload, and the stored bytes are checked
 * again, since removing metadata joins what was around it, and decoded
 * once, since every derived size depends on them.
 */
final readonly class WorkingCopies
{
    /** The widest copy accepted, which is also the widest derived size. */
    public const int MAX_WIDTH = 2560;

    /** How far a copy's proportions may be from the original's: rounding, not another picture. */
    private const float PROPORTION_TOLERANCE = 0.01;

    private const array MEDIA_TYPES = ['image/jpeg', 'image/png'];

    public function __construct(
        private DerivedImages $derived,
        private MediaFiles $files,
        private ChunkedUploads $uploads,
        private FileTypes $types,
        private MetadataStripper $stripper,
    ) {}

    /**
     * The working copy to keep for an image of this type and size (as it
     * shows, the right way up); null without an upload, or when the image
     * does not need one.
     *
     * @throws ValidationFailed `copy` → `incomplete`, `unsupported_type`, `invalid_file`,
     *                          `not_narrower`, `too_wide`, `proportions`, `too_large`
     */
    public function inspect(?Upload $upload, string $mime, ?int $width, ?int $height): ?WorkingCopy
    {
        if ($upload === null || $width === null || $height === null || ! $this->derived->acceptsCopy($mime, $width, $height)) {
            return null;
        }

        if (! $upload->isComplete()) {
            throw new ValidationFailed(['copy' => 'incomplete']);
        }

        $path = $this->uploads->path($upload);

        try {
            $type = $this->types->detect($path, $upload->name);

            if ($type === null || ! in_array($type->mime, self::MEDIA_TYPES, true)) {
                throw new ValidationFailed(['copy' => 'unsupported_type']);
            }

            return $this->measure($path, $type, $width, $height);
        } catch (UnreadableFile) {
            throw new ValidationFailed(['copy' => 'invalid_file']);
        }
    }

    /**
     * Stores the working copy the asset keeps, if any, from its upload.
     *
     * @throws ValidationFailed `copy` → `invalid_file` when the stored file fails its checks
     */
    public function store(Asset $asset, ?Upload $upload): void
    {
        $copy = $asset->copy;

        if ($copy === null || $upload === null) {
            return;
        }

        $type = new FileType($copy->mime, $copy->extension(), AssetKind::Image);

        try {
            $this->files->storeCopy($asset, $copy, function (string $path) use ($asset, $upload, $copy, $type): void {
                $this->stripper->strip($this->uploads->path($upload), $path, $type);

                if ($this->types->detect($path, $upload->name)?->mime !== $copy->mime
                    || $this->measure($path, $type, (int) $asset->width, (int) $asset->height) != $copy
                    || ! $this->derived->decodes($path, $copy->mime, $copy->width, $copy->height)) {
                    throw new UnreadableFile('The stored copy is not what was uploaded.');
                }
            });
        } catch (UnreadableFile) {
            throw new ValidationFailed(['copy' => 'invalid_file']);
        }
    }

    /**
     * The copy in the file at `$path`, once it passes as a copy of an image
     * of `$width` × `$height`. Pixels are never decoded here: only headers.
     *
     * @throws ValidationFailed
     * @throws UnreadableFile
     */
    private function measure(string $path, FileType $type, int $width, int $height): WorkingCopy
    {
        $size = @getimagesize($path);

        // A copy is drawn the right way up: one that asks to be turned is not the original's picture.
        if ($size === false || $size[0] < 1 || $size[1] < 1 || $this->stripper->orientation($path, $type) !== 1) {
            throw new ValidationFailed(['copy' => 'invalid_file']);
        }

        [$copyWidth, $copyHeight] = $size;
        $error = match (true) {
            $copyWidth >= $width => 'not_narrower',
            $copyWidth > self::MAX_WIDTH => 'too_wide',
            abs(($copyWidth / $copyHeight) / ($width / $height) - 1) > self::PROPORTION_TOLERANCE => 'proportions',
            ! $this->derived->processes($type->mime, $copyWidth, $copyHeight) => 'too_large',
            default => null,
        };

        if ($error !== null) {
            throw new ValidationFailed(['copy' => $error]);
        }

        return new WorkingCopy($copyWidth, $copyHeight, $type->mime);
    }
}
