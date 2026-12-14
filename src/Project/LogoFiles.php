<?php

declare(strict_types=1);

namespace Croon\Project;

use Croon\Support\Clock;
use Croon\Support\SystemClock;
use Croon\Validation\ValidationFailed;
use RuntimeException;

/**
 * Checks and stores the project's images (its logos and icon, see
 * `ProjectImage`) in `storage/project/`, which is never served directly.
 * Only PNG, JPEG, and WebP images up to 1 MB are accepted, judged by their
 * content rather than by what the client says: SVG could carry scripts, and
 * a file that is an image and also a page or a script (a polyglot) is
 * refused. Each upload gets a random name, so its URL changes with it and
 * can be cached for good.
 *
 * A replaced image's file is not deleted with the change, which may still
 * roll back: files that are none of the current images are removed by a
 * later change once they are an hour old, long after any request that
 * wrote or read them has ended.
 */
final readonly class LogoFiles
{
    public const int MAX_BYTES = 1_048_576;

    /** Accepted images by extension, with the media type they are served with. */
    public const array TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'];

    private const array IMAGE_TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];

    /**
     * Markup has no place in these images; finding it marks a file that is
     * also a page or a script: PHP's open tags (`<?php`, `<?=`, and the short
     * `<?` before a space) and HTML elements that run or embed content. XMP
     * metadata (`<?xpacket`) is not markup of this kind.
     */
    private const string MARKUP = '/<\?(?:php|=|\s)|<(?:script|html|body|svg|iframe|object|embed|!doctype)\b/i';

    /** How long a file that is none of the current images is kept, in seconds. */
    private const int UNUSED_GRACE = 3600;

    public function __construct(
        private string $directory,
        private Clock $clock = new SystemClock(),
    ) {}

    /**
     * Stores an image after checking it, also against the size and shape
     * `$image` needs, and returns it.
     *
     * @param  string  $type  the media type the client declares
     *
     * @throws ValidationFailed `type` → `unsupported_type` or `type_mismatch`; `data` → `too_large`, `invalid_image`, `too_small`, or `not_square`
     */
    public function store(string $bytes, string $type, ProjectImage $image): Logo
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new ValidationFailed(['type' => 'unsupported_type']);
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            throw new ValidationFailed(['data' => 'too_large']);
        }

        $size = getimagesizefromstring($bytes);
        $extension = $size === false ? null : (self::IMAGE_TYPES[$size[2]] ?? null);

        if ($size === false || $extension === null || $size[0] < 1 || $size[1] < 1 || preg_match(self::MARKUP, $bytes) === 1) {
            throw new ValidationFailed(['data' => 'invalid_image']);
        }

        if (self::TYPES[$extension] !== $type) {
            throw new ValidationFailed(['type' => 'type_mismatch']);
        }

        $image->check($size[0], $size[1]);

        if (! is_dir($this->directory) && ! mkdir($this->directory, 0o775, true) && ! is_dir($this->directory)) {
            throw new RuntimeException(sprintf('Could not create "%s".', $this->directory));
        }

        $logo = new Logo(bin2hex(random_bytes(16)) . '.' . $extension, $size[0], $size[1]);

        if (file_put_contents($this->path($logo), $bytes, LOCK_EX) !== strlen($bytes)) {
            throw new RuntimeException('Could not store the image.');
        }

        return $logo;
    }

    /**
     * Removes image files other than `$current` that are older than the
     * grace period: replaced or removed images, and uploads whose change
     * did not commit.
     *
     * @param  list<Logo>  $current
     */
    public function removeUnused(array $current): void
    {
        $limit = $this->clock->now()->getTimestamp() - self::UNUSED_GRACE;
        $kept = array_map(static fn(Logo $logo): string => $logo->file, $current);

        foreach (glob($this->directory . '/*') ?: [] as $path) {
            $file = basename($path);

            if (! in_array($file, $kept, true) && preg_match('/^' . Logo::FILE_PATTERN . '$/D', $file) === 1 && filemtime($path) < $limit) {
                unlink($path);
            }
        }
    }

    public function path(Logo $logo): string
    {
        return $this->directory . '/' . $logo->file;
    }
}
