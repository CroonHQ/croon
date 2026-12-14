<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Closure;
use Croon\Update\HttpClient;
use Croon\Update\HttpResponse;
use Croon\Update\UpdateFailed;

/**
 * An HTTP client that answers from a map of URLs to bodies, honouring
 * ranges unless told to ignore them, and records what was asked. A URL
 * mapped to an int answers that status; one in `$unreachable` fails. A
 * POST answers from `$posts`, a status and a body per URL (404 without
 * one), and is recorded with its body in `$posted`.
 *
 * Mutable by design: tests change its answers between requests.
 */
final class FakeHttp implements HttpClient
{
    /** @var list<array{string, ?int, ?int}> */
    public array $requests = [];

    /** @var list<string> */
    public array $unreachable = [];

    /** @var array<string, array{int, string}> */
    public array $posts = [];

    /** @var list<array{string, array<string, mixed>}> */
    public array $posted = [];

    /** @var (Closure(string): void)|null what happens while the service at that address takes to answer */
    public ?Closure $whilePosting = null;

    /**
     * @param  array<string, string|int>  $answers
     */
    public function __construct(
        public array $answers = [],
        public bool $ignoreRanges = false,
    ) {}

    public function get(string $url, int $maxBytes): HttpResponse
    {
        [$status, $body] = $this->answer($url, null, null);

        if (strlen($body) > $maxBytes) {
            throw new UpdateFailed('too_large', 'Too large.');
        }

        return new HttpResponse($status, $body);
    }

    public function postJson(string $url, array $body, int $maxBytes): HttpResponse
    {
        $this->posted[] = [$url, $body];

        if ($this->whilePosting !== null) {
            ($this->whilePosting)($url);
        }

        if (in_array($url, $this->unreachable, true)) {
            throw new UpdateFailed('unreachable', 'Connection refused.');
        }

        [$status, $answer] = $this->posts[$url] ?? [404, ''];

        if (strlen($answer) > $maxBytes) {
            throw new UpdateFailed('too_large', 'Too large.');
        }

        return new HttpResponse($status, $answer);
    }

    public function download(string $url, string $path, int $maxBytes, ?int $from = null, ?int $to = null): int
    {
        [$status, $body] = $this->answer($url, $from, $to);
        file_put_contents($path, substr($body, 0, $maxBytes));

        if (strlen($body) > $maxBytes) {
            throw new UpdateFailed('too_large', 'Too large.');
        }

        return $status;
    }

    /**
     * @return array{int, string}
     */
    private function answer(string $url, ?int $from, ?int $to): array
    {
        $this->requests[] = [$url, $from, $to];
        $answer = $this->answers[$url] ?? 404;

        if (in_array($url, $this->unreachable, true)) {
            throw new UpdateFailed('unreachable', 'Connection refused.');
        }

        if (is_int($answer)) {
            return [$answer, ''];
        }

        if ($from === null || $this->ignoreRanges) {
            return [200, $answer];
        }

        return [206, substr($answer, $from, $to === null ? null : $to - $from + 1)];
    }
}
