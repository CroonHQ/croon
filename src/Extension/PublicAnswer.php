<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Http\ProblemResponse;

/**
 * What a public endpoint answers: a status, a JSON body, and headers, or a
 * private file to download (`file()`). The core adds the CORS headers,
 * and `Cache-Control: no-store` to the answer of a POST unless the
 * endpoint sets its own. Part of the extension contract (see
 * https://croon.dev/docs/extensions).
 */
final readonly class PublicAnswer
{
    /**
     * @param  array<mixed>  $body  encoded as JSON
     * @param  array<string, string>  $headers
     * @param  PrivateFile|null  $file  a file to send instead of the body
     */
    public function __construct(
        public int $status,
        public array $body,
        public array $headers = [],
        public ?PrivateFile $file = null,
    ) {}

    /**
     * `$file` as a download, streamed by the core, which sets every header
     * itself: an attachment under the file's name, its type only when it is
     * one browsers never run (a PDF, an image, plain text, office
     * documents), never cached, sandboxed, and never sniffed. A file no
     * longer on disk is answered 404.
     */
    public static function file(PrivateFile $file): self
    {
        return new self(200, [], [], $file);
    }

    /**
     * @param  array<mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function json(array $body, int $status = 200, array $headers = []): self
    {
        return new self($status, $body, $headers);
    }

    /**
     * An error as the admin API answers one (RFC 9457 problem details,
     * `application/problem+json`): a sentence, a `reason` code a site can
     * act on, and other members, such as `retryAfter`.
     *
     * @param  array<string, mixed>  $members
     * @param  array<string, string>  $headers
     */
    public static function problem(int $status, string $detail, ?string $reason = null, array $members = [], array $headers = []): self
    {
        return new self(
            $status,
            ProblemResponse::body($status, $detail, ($reason === null ? [] : ['reason' => $reason]) + $members),
            $headers + ['Content-Type' => ProblemResponse::CONTENT_TYPE],
        );
    }

    /**
     * A problem (see `problem()`) with errors keyed by the field they are
     * about, by API name: `{"errors": {"email": "required"}}`, with 422 by
     * default.
     *
     * @param  array<string, string>  $errors
     */
    public static function errors(array $errors, int $status = 422): self
    {
        return self::problem($status, 'Some fields are invalid.', members: ['errors' => (object) $errors]);
    }
}
