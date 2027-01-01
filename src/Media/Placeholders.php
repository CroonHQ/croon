<?php

declare(strict_types=1);

namespace Croon\Media;

use Generator;
use RuntimeException;

/**
 * Makes images' placeholders: the whole image at most 20 pixels a side, in
 * WebP, as a data URI of some 300 bytes that a site shows, enlarged, while
 * the image loads. They are made after a response, so an upload never
 * waits for its own nor fails with it: the request that stored a file
 * makes its placeholder, and each request takes a few of the images that
 * still have none, such as those stored before placeholders existed. A
 * lock lets one request at a time do it, so images are never decoded in
 * parallel for this.
 *
 * An image that shows what is behind it has none, since its placeholder
 * would stay visible through it, and neither does one the server cannot
 * process. Each is tried once: it stops being pending before it is
 * decoded, so an image that makes the host kill the request does not stop
 * the rest. One whose file is not whole yet is not tried, and waits.
 */
final readonly class Placeholders
{
    private const int LONGEST_SIDE = 20;

    /** The images read from the database at once. */
    private const int BATCH = 100;

    /** The least a request goes on looking for an image whose file is there. */
    private const float SEARCH_SECONDS = 0.5;

    /** Room for the file of any placeholder. */
    private const int LARGEST_BYTES = 4096;

    /**
     * @param  string  $file  the start of the paths of the lock and of the file each one is written to before it is stored
     */
    public function __construct(
        private AssetRepository $assets,
        private DerivedImages $derived,
        private string $file,
    ) {}

    /**
     * Makes pending placeholders until none is left or `$budget` seconds
     * have passed (one at least, if its file is found soon), and answers how many images it tried;
     * none while another request is at it, or where the server writes no
     * WebP.
     */
    public function makePending(float $budget): int
    {
        if ($this->assets->withoutPlaceholder(1) === [] || ! $this->derived->writesWebp()) {
            return 0;
        }

        $lock = @fopen($this->file . '.lock', 'c');

        if ($lock === false) {
            return 0;
        }

        try {
            return flock($lock, LOCK_EX | LOCK_NB) && $this->canWrite() ? $this->makeUntil(hrtime(true) + (int) ($budget * 1e9)) : 0;
        } finally {
            fclose($lock);
        }
    }

    /**
     * Whether the disk takes a file as large as a placeholder: on a full
     * one, images wait instead of being tried in vain.
     */
    private function canWrite(): bool
    {
        $written = @file_put_contents($this->file, str_repeat("\0", self::LARGEST_BYTES));

        if (is_file($this->file)) {
            unlink($this->file);
        }

        return $written === self::LARGEST_BYTES;
    }

    private function makeUntil(int $deadline): int
    {
        $tried = 0;
        $searchUntil = max($deadline, hrtime(true) + (int) (self::SEARCH_SECONDS * 1e9));

        foreach ($this->pending() as $asset) {
            if ($this->hasSource($asset) && $this->assets->claimPlaceholder($asset)) {
                $placeholder = $this->make($asset);

                if ($placeholder !== null) {
                    $this->assets->savePlaceholder($asset, $placeholder);
                }

                $tried++;
            }

            if (hrtime(true) >= ($tried > 0 ? $deadline : $searchUntil)) {
                break;
            }
        }

        return $tried;
    }

    /**
     * Whether the image's file is there, whole. It may still be on its way,
     * as when a backup is restored by hand, or in a folder PHP cannot write
     * to: the image stays pending, and the rest go on.
     */
    private function hasSource(Asset $asset): bool
    {
        try {
            return $this->derived->hasSource($asset);
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * Every pending image, newest first, read a few at a time.
     *
     * @return Generator<int, Asset>
     */
    private function pending(): Generator
    {
        $last = null;

        do {
            $assets = $this->assets->withoutPlaceholder(self::BATCH, $last);

            foreach ($assets as $asset) {
                yield $asset;
                $last = $asset->id;
            }
        } while (count($assets) === self::BATCH);
    }

    private function make(Asset $asset): ?string
    {
        $file = "{$this->file}-{$asset->id}";

        try {
            if ($this->derived->reducedCopy($asset, self::LONGEST_SIDE, $file) === null) {
                return null;
            }

            $webp = (string) file_get_contents($file);

            return self::isOpaque($webp) ? 'data:image/webp;base64,' . base64_encode($webp) : null;
        } catch (RuntimeException) {
            // An image that cannot be decoded has no derived sizes either: sites show it as uploaded.
            return null;
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * Whether a WebP file has no transparency, as its first chunk says: a
     * lossy image alone has none, and the other two carry a flag for it.
     */
    private static function isOpaque(string $webp): bool
    {
        return match (substr($webp, 12, 4)) {
            'VP8 ' => true,
            'VP8X' => (ord($webp[20] ?? "\xFF") & 0x10) === 0,
            'VP8L' => (ord($webp[24] ?? "\xFF") & 0x10) === 0,
            default => false,
        };
    }
}
