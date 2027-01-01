<?php

declare(strict_types=1);

namespace Croon\Media;

use RuntimeException;

/**
 * Derived sizes of images, made on their first request and saved in
 * `media/`, so the web server serves them as files from then on. Only the
 * sizes of `Variant` exist, in the formats `formats()` lists, never wider
 * than the original; images the server cannot read (SVG, which no
 * processor is asked to read, among them), or too large to process in its
 * memory (`ImageLimits`), have none and are served as uploaded. An image
 * too large that came with a working copy (`WorkingCopies`) is the
 * exception: its sizes are made from the copy, and never wider than it.
 */
final readonly class DerivedImages
{
    /** Formats of derived images, by extension. */
    public const array MEDIA_TYPES = ['webp' => 'image/webp', 'jpg' => 'image/jpeg', 'png' => 'image/png', 'avif' => 'image/avif'];

    /** The format of an original's derived images besides WebP. */
    private const array OWN_FORMAT = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'png', 'image/webp' => 'webp', 'image/avif' => 'avif'];

    /** Seconds a size rests after its making killed a request, so a host that always kills is not hit on every request. */
    private const int RETRY_AFTER = 3600;

    public function __construct(
        private ?ImageProcessor $processor,
        private ImageLimits $limits,
        private MediaFiles $files,
    ) {}

    /**
     * Whether the server can make derived sizes of the asset.
     */
    public function derivable(Asset $asset): bool
    {
        if ($asset->kind !== AssetKind::Image || $asset->width === null || $asset->height === null) {
            return false;
        }

        return $asset->copy === null
            ? $this->processes($asset->mime, $asset->width, $asset->height)
            : $this->processes($asset->copy->mime, $asset->copy->width, $asset->copy->height);
    }

    /**
     * Whether the server can read an image of this type and fit it in memory.
     */
    public function processes(string $mime, int $width, int $height): bool
    {
        return $this->processor?->reads($mime) === true && $this->limits->allows($width, $height);
    }

    /**
     * Whether an image needs a working copy to have derived sizes: the
     * server processes images, but not this one by itself. An SVG has no
     * pixels to reduce.
     */
    public function acceptsCopy(string $mime, int $width, int $height): bool
    {
        return $this->processor !== null
            && $mime !== SvgSanitizer::MIME
            && ! $this->processes($mime, $width, $height);
    }

    /**
     * The most pixels an image may have for the server to process it; null
     * on a server that processes no images.
     */
    public function maxPixels(): ?int
    {
        return $this->processor === null ? null : $this->limits->maxPixels;
    }

    /**
     * The widths its derived sizes come in, narrowest first: those of
     * `Variant` up to the width of what they are made from.
     *
     * @return list<int>
     */
    public function widths(Asset $asset): array
    {
        if (! $this->derivable($asset)) {
            return [];
        }

        $widest = $asset->copy->width ?? (int) $asset->width;

        return array_values(array_filter(Variant::WIDTHS, static fn(int $width): bool => $width <= $widest));
    }

    /**
     * Formats its derived sizes come in: WebP first, then that of the file
     * they are made from.
     *
     * @return list<string>
     */
    public function formats(Asset $asset): array
    {
        $writes = $this->processor?->writes() ?? [];
        $formats = array_unique(['webp', self::OWN_FORMAT[$asset->copy->mime ?? $asset->mime] ?? 'png']);

        return array_values(array_intersect($formats, $writes));
    }

    /**
     * Whether the server reads AVIF, so uploads in it are accepted and processed.
     */
    public function readsAvif(): bool
    {
        return $this->processor?->reads('image/avif') === true;
    }

    /**
     * Whether the file its derived sizes are made from, the original or
     * its working copy, is whole in `media/`. One still arriving by FTP
     * may already have its name, and decodes as a picture that is part
     * grey. The size of a working copy is stored nowhere, so its end tells.
     */
    public function hasSource(Asset $asset): bool
    {
        $this->files->settle($asset);

        if ($asset->copy === null) {
            $path = $this->files->originalPath($asset);

            return is_file($path) && filesize($path) === $asset->size;
        }

        $path = $this->files->copyPath($asset, $asset->copy);
        $end = $asset->copy->mime === 'image/png' ? "IEND\xAE\x42\x60\x82" : "\xFF\xD9";

        return is_file($path) && str_ends_with((string) file_get_contents($path), $end);
    }

    /**
     * Whether the server writes WebP.
     */
    public function writesWebp(): bool
    {
        return in_array('webp', $this->processor?->writes() ?? [], true);
    }

    /**
     * Whether the server can decode this file, which headers alone do not
     * tell: it makes the smallest size of it and discards the result. An
     * image narrower than that size never has one made, so it passes.
     */
    public function decodes(string $path, string $mime, int $width, int $height): bool
    {
        if ($this->processor === null) {
            return true;
        }

        $frame = (new Variant(Variant::WIDTHS[0]))->frame($width, $height, FocalPoint::center());
        $format = $this->processor->writes()[0] ?? null;

        if ($frame === null || $format === null) {
            return true;
        }

        $trial = $path . '.trial.part';

        try {
            $this->processor->render($path, $mime, 1, $frame, $format, $trial);

            return true;
        } catch (RuntimeException) {
            return false;
        } finally {
            if (is_file($trial)) {
                unlink($trial);
            }
        }
    }

    /**
     * Writes a reduced copy of an image to `$destination`: scaled to fit
     * `$longestSide` pixels (never enlarged), turned the right way up, and
     * encoded anew in WebP, or JPEG where the server writes no WebP, so
     * none of the original's bytes or metadata go with it. It answers the
     * copy's media type, width, and height; null when the server cannot
     * process the image (an SVG, one too large for its memory without a
     * working copy, or a server without an image library).
     *
     * @param  int<1, max>  $longestSide
     * @return array{mime: string, width: int<1, max>, height: int<1, max>}|null
     *
     * @throws RuntimeException when the image could not be read or written
     */
    public function reducedCopy(Asset $asset, int $longestSide, string $destination): ?array
    {
        $format = array_values(array_intersect(['webp', 'jpg'], $this->processor?->writes() ?? []))[0] ?? null;

        if ($format === null || $this->processor === null || ! $this->derivable($asset)) {
            return null;
        }

        $copy = $asset->copy;
        $width = max(1, $copy->width ?? (int) $asset->width);
        $height = max(1, $copy->height ?? (int) $asset->height);
        $scale = min(1, $longestSide / max($width, $height));
        $frame = new Frame(0, 0, $width, $height, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        $this->files->settle($asset);

        // A working copy is stored the right way up, whatever way the original is.
        if ($copy === null) {
            $this->processor->render($this->files->originalPath($asset), $asset->mime, $asset->orientation, $frame, $format, $destination);
        } else {
            $this->processor->render($this->files->copyPath($asset, $copy), $copy->mime, 1, $frame, $format, $destination);
        }

        return ['mime' => self::MEDIA_TYPES[$format], 'width' => $frame->targetWidth, 'height' => $frame->targetHeight];
    }

    /**
     * Whether an earlier request died making this size: until it is tried
     * again, the image is served as uploaded instead.
     */
    public function abandoned(Asset $asset, Variant $variant, string $format): bool
    {
        $path = $this->files->variantPath($asset, $variant, $format);

        return is_file($path . '.lock') && ! is_file($path);
    }

    /**
     * The path of a derived image, made now if it does not exist yet; null
     * when that size or format does not exist for the asset, or for an hour
     * after a request died making it, as when a host kills a process using
     * too much memory. Requests for the same image take turns, so it is
     * made once.
     */
    public function path(Asset $asset, Variant $variant, string $format): ?string
    {
        if (! $this->derivable($asset) || ! in_array($format, $this->formats($asset), true)) {
            return null;
        }

        $copy = $asset->copy;
        $frame = $variant->frame($copy->width ?? (int) $asset->width, $copy->height ?? (int) $asset->height, $asset->focalPoint ?? FocalPoint::center());
        $path = $this->files->variantPath($asset, $variant, $format);

        if ($frame === null || $this->processor === null) {
            return null;
        }

        if (is_file($path)) {
            return $path;
        }

        $this->files->settle($asset);

        MediaFiles::ensureDirectory(dirname($path));
        $waiting = is_file($path . '.lock');
        $lock = fopen($path . '.lock', 'c');

        if ($lock === false) {
            throw new RuntimeException('Could not lock the derived image.');
        }

        $resting = false;

        try {
            flock($lock, LOCK_EX);
            clearstatcache(true);

            // A lock still there with no image and nobody holding it outlived the request that took it.
            $resting = $waiting && ! is_file($path) && time() - (int) @filemtime($path . '.lock') < self::RETRY_AFTER;

            if ($resting) {
                return null;
            }

            if (! is_file($path)) {
                // Dated now, so the rest counts from this attempt if it dies too.
                touch($path . '.lock');
                $partial = $path . '.' . bin2hex(random_bytes(4)) . '.part';

                // A working copy is stored the right way up, whatever way the original is.
                if ($copy === null) {
                    $this->processor->render($this->files->originalPath($asset), $asset->mime, $asset->orientation, $frame, $format, $partial);
                } else {
                    $this->processor->render($this->files->copyPath($asset, $copy), $copy->mime, 1, $frame, $format, $partial);
                }

                if (! rename($partial, $path)) {
                    unlink($partial);

                    throw new RuntimeException('Could not save the derived image.');
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);

            if (! $resting && is_file($path . '.lock')) {
                unlink($path . '.lock');
            }
        }

        return $path;
    }
}
