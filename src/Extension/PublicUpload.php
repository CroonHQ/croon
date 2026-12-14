<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * A file sent with a multipart request to a public endpoint, as the
 * client named it, in a temporary file that is deleted once the request
 * ends: keep it with `PrivateFiles::store()`. Its type is the one the
 * client sent, which only says what it claims; check the file itself
 * before trusting it. Part of the extension contract (see
 * https://croon.dev/docs/extensions).
 */
final readonly class PublicUpload
{
    /**
     * @param  string  $field  the form field it was sent as, such as `cv` (`cv[]` arrives as `cv`)
     * @param  string  $name  the file's name on the client, without any folder
     * @param  string  $type  the media type the client sent, `application/octet-stream` when none
     * @param  int  $size  in bytes
     * @param  string  $path  the temporary file
     */
    public function __construct(
        public string $field,
        public string $name,
        public string $type,
        public int $size,
        public string $path,
    ) {}
}
