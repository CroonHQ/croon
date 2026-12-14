<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Application;

/**
 * Outbound HTTP with what shared hosts offer: the curl extension when it is
 * there, PHP's own stream wrapper (`allow_url_fopen`) otherwise. Bodies
 * arrive piece by piece and stop at the caller's limit. Requests carry no
 * cookie or identifier beyond the version in the user agent, so checking
 * for updates sends nothing about the installation; only a POST carries
 * what its caller puts in it.
 */
final readonly class NativeHttpClient implements HttpClient
{
    private const int MAX_REDIRECTS = 5;

    private const int PIECE = 65_536;

    public function __construct(private int $timeout = 20) {}

    /**
     * Whether this server can make outbound requests at all.
     */
    public static function available(): bool
    {
        return function_exists('curl_init') || filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL);
    }

    public function get(string $url, int $maxBytes): HttpResponse
    {
        $body = '';
        $status = $this->fetch($url, [], $maxBytes, static function (string $piece) use (&$body): void {
            $body .= $piece;
        });

        return new HttpResponse($status, $body);
    }

    public function postJson(string $url, array $body, int $maxBytes): HttpResponse
    {
        $received = '';
        $status = $this->fetch($url, ['Content-Type: application/json'], $maxBytes, static function (string $piece) use (&$received): void {
            $received .= $piece;
        }, json_encode((object) $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return new HttpResponse($status, $received);
    }

    public function download(string $url, string $path, int $maxBytes, ?int $from = null, ?int $to = null): int
    {
        $file = @fopen($path, 'wb');

        if ($file === false) {
            throw new UpdateFailed('write_failed', 'Could not write the download.');
        }

        try {
            return $this->fetch($url, $from === null ? [] : ['Range: bytes=' . $from . '-' . ($to ?? '')], $maxBytes, static function (string $piece) use ($file): void {
                if (fwrite($file, $piece) !== strlen($piece)) {
                    throw new UpdateFailed('write_failed', 'Could not write the download.');
                }
            });
        } finally {
            fclose($file);
        }
    }

    /**
     * Sends a GET, or a POST of `$post`, and passes the body to `$write`
     * piece by piece.
     *
     * @param  list<string>  $headers
     * @param  callable(string): void  $write
     *
     * @throws UpdateFailed
     */
    private function fetch(string $url, array $headers, int $maxBytes, callable $write, ?string $post = null): int
    {
        if (preg_match('#^https?://#i', $url) !== 1) {
            throw new UpdateFailed('unreachable', 'Only http and https addresses can be fetched.');
        }

        $headers = ['User-Agent: Croon/' . Application::VERSION, 'Accept: */*', ...$headers];
        $received = 0;
        $capped = static function (string $piece) use (&$received, $maxBytes, $write): void {
            $received += strlen($piece);

            if ($received > $maxBytes) {
                throw new UpdateFailed('too_large', sprintf('The answer is larger than %d bytes.', $maxBytes));
            }

            $write($piece);
        };

        return function_exists('curl_init') ? $this->curl($url, $headers, $capped, $post) : $this->stream($url, $headers, $capped, $post);
    }

    /**
     * @param  list<string>  $headers
     * @param  callable(string): void  $write
     */
    private function curl(string $url, array $headers, callable $write, ?string $post): int
    {
        $failure = null;
        $handle = curl_init($url);

        if ($post !== null) {
            curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post]);
        }

        curl_setopt_array($handle, [
            CURLOPT_FOLLOWLOCATION => $post === null,
            CURLOPT_MAXREDIRS => self::MAX_REDIRECTS,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $headers,
            // Returning fewer bytes than given stops the transfer.
            CURLOPT_WRITEFUNCTION => static function (mixed $handle, string $piece) use ($write, &$failure): int {
                try {
                    $write($piece);
                } catch (UpdateFailed $exception) {
                    $failure = $exception;

                    return 0;
                }

                return strlen($piece);
            },
        ]);
        $done = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);

        if ($failure instanceof UpdateFailed) {
            throw $failure;
        }

        if ($done === false) {
            throw new UpdateFailed('unreachable', sprintf('Could not fetch %s: %s', $url, $error));
        }

        return $status;
    }

    /**
     * @param  list<string>  $headers
     * @param  callable(string): void  $write
     */
    private function stream(string $url, array $headers, callable $write, ?string $post): int
    {
        $context = stream_context_create(['http' => [
            'method' => $post === null ? 'GET' : 'POST',
            'header' => $headers,
            'content' => $post ?? '',
            'timeout' => $this->timeout,
            'follow_location' => $post === null ? 1 : 0,
            'max_redirects' => self::MAX_REDIRECTS,
            'ignore_errors' => true,
        ]]);
        $source = @fopen($url, 'rb', false, $context);

        if ($source === false) {
            throw new UpdateFailed('unreachable', sprintf('Could not fetch %s.', $url));
        }

        try {
            $status = 0;

            // The last status line, after any redirects.
            $lines = stream_get_meta_data($source)['wrapper_data'] ?? [];

            foreach (is_array($lines) ? $lines : [] as $line) {
                if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
                    $status = (int) $match[1];
                }
            }

            while (! feof($source)) {
                $piece = fread($source, self::PIECE);

                if ($piece === false) {
                    throw new UpdateFailed('unreachable', sprintf('The answer of %s broke off.', $url));
                }

                $write($piece);
            }
        } finally {
            fclose($source);
        }

        return $status;
    }
}
