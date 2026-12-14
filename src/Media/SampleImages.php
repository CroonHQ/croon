<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Project\ProjectSettingsRepository;
use Croon\Validation\ValidationFailed;
use Throwable;

/**
 * Makes the images sample records show in fields that take images, so a
 * site can be built before anyone uploads a file: a picture drawn here
 * (`SamplePicture`) of the shape the field asks for, added to the media
 * library as a sample file, which removing samples takes once nothing
 * uses it. Records share a few of each shape (`PER_SHAPE`), enough to
 * tell cards apart without filling the library.
 */
final readonly class SampleImages
{
    /** Sample images of one shape that sample records share. */
    public const int PER_SHAPE = 3;

    /** The shape of the images made for a field that names none: that of most photographs. */
    public const string DEFAULT_RATIO = '3:2';

    /** How far an image's shape may be from a ratio and still have it: rounding to whole pixels. */
    private const float TOLERANCE = 0.01;

    public function __construct(
        private AssetLibrary $library,
        private ChunkedUploads $uploads,
        private MediaFiles $files,
        private ProjectSettingsRepository $settings,
    ) {}

    /**
     * Whether this server can draw them: PHP's zlib, which nearly every
     * host has, compresses the picture.
     */
    public function available(): bool
    {
        return function_exists('gzcompress');
    }

    /**
     * A new sample image of the shape `$ratio` (`16:9`), in the colours of
     * `$variant`, added to the library's root by `$actorId`.
     *
     * @throws ValidationFailed when the project's upload limit does not take it
     */
    public function make(string $ratio, int $variant, string $actorId): Asset
    {
        [$across, $down] = self::ratio($ratio);
        $upload = $this->uploads->fromContents(
            SamplePicture::ofRatio($across, $down, $variant)->png(),
            sprintf('sample-%dx%d-%d.png', $across, $down, $variant + 1),
            $actorId,
            $this->settings->get()->maxUploadBytes(),
        );

        try {
            return $this->library->create($upload, $actorId, true, sample: true);
        } catch (Throwable $exception) {
            $this->uploads->remove($upload);

            throw $exception;
        }
    }

    /**
     * Removes the files of an image made by a change that did not go
     * through: its row goes with the change, and its files would stay.
     */
    public function discard(Asset $asset): void
    {
        $this->files->remove($asset->id);
    }

    /**
     * Whether `$asset` is an image of the shape `$ratio`.
     */
    public static function hasRatio(Asset $asset, string $ratio): bool
    {
        [$across, $down] = self::ratio($ratio);

        if ($asset->width === null || $asset->height === null || $asset->height === 0) {
            return false;
        }

        return abs($asset->width / $asset->height - $across / $down) <= self::TOLERANCE * $across / $down;
    }

    /**
     * The two sides of a ratio such as `16:9`; 3:2 for one that does not read.
     *
     * @return array{0: positive-int, 1: positive-int}
     */
    private static function ratio(string $ratio): array
    {
        $sides = array_map(intval(...), explode(':', $ratio));

        return count($sides) === 2 && $sides[0] > 0 && $sides[1] > 0 ? [$sides[0], $sides[1]] : [3, 2];
    }
}
