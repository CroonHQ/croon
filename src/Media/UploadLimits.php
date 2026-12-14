<?php

declare(strict_types=1);

namespace Croon\Media;

/**
 * How big the chunks of an upload are. Each chunk is one request, so it
 * must fit PHP's `upload_max_filesize` and `post_max_size` (with room for
 * the rest of the form), which shared hosts often keep small: chunks are 2
 * MB, or less on such a server. The file as a whole is limited only by the
 * project's maximum upload size, whatever PHP allows per request.
 */
final readonly class UploadLimits
{
    public const int CHUNK_BYTES = 2_097_152;

    /** Room left in `post_max_size` for the form's other parts. */
    private const int FORM_OVERHEAD = 65_536;

    private const int MIN_CHUNK_BYTES = 65_536;

    /** The largest request body PHP accepts here, in bytes; 0 for no limit. */
    public int $requestBytes;

    public int $chunkBytes;

    public function __construct(?string $uploadMaxFilesize = null, ?string $postMaxSize = null)
    {
        $file = ImageLimits::bytes($uploadMaxFilesize ?? (string) ini_get('upload_max_filesize'));
        $post = ImageLimits::bytes($postMaxSize ?? (string) ini_get('post_max_size'));
        $limits = array_filter([$file, $post > 0 ? $post - self::FORM_OVERHEAD : 0], static fn(int $bytes): bool => $bytes > 0);

        $this->requestBytes = $limits === [] ? 0 : min($limits);
        $this->chunkBytes = max(self::MIN_CHUNK_BYTES, min(self::CHUNK_BYTES, $this->requestBytes ?: self::CHUNK_BYTES));
    }
}
