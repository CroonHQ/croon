<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Application;
use Croon\Webhooks\UnsafeDestination;
use Croon\Webhooks\UrlGuard;
use CurlHandle;

/**
 * The `PublicHttp` packages get: the URL guard of webhooks decides where a
 * request may go, never to a private network, and PHP's curl extension
 * connects to the address it checked (`CURLOPT_RESOLVE`), over HTTPS only,
 * never through a proxy, following no redirect, refusing an answer from
 * any other address, and stopping at the caller's size and a few seconds
 * (a JSON POST waits as long as its caller says, up to a minute), which
 * suits shared hosting. Without curl nothing is fetched.
 */
final readonly class CurlPublicHttp implements PublicHttp
{
    /** The longest `postJson()` waits for an answer, well within a shared host's time limit. */
    public const int LONGEST_WAIT = 60;

    public function __construct(
        private UrlGuard $guard,
        private int $timeoutSeconds = 5,
    ) {}

    public function get(string $url, int $maxBytes): PublicResponse
    {
        return $this->request($url, null, $maxBytes);
    }

    public function post(string $url, array $form, int $maxBytes): PublicResponse
    {
        return $this->request($url, http_build_query($form, '', '&', PHP_QUERY_RFC1738), $maxBytes, ['Content-Type: application/x-www-form-urlencoded']);
    }

    public function postJson(string $url, string $json, array $headers, int $maxBytes, int $timeoutSeconds): PublicResponse
    {
        $lines = [];
        $contentType = 'Content-Type: application/json';

        foreach ($headers as $name => $value) {
            // A control character could end the header and add another: nothing is sent.
            if (preg_match('/^[A-Za-z0-9-]+$/D', $name) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                return PublicResponse::none();
            }

            if (strtolower($name) === 'content-type') {
                $contentType = $name . ': ' . $value;
            } else {
                $lines[] = $name . ': ' . $value;
            }
        }

        return $this->request($url, $json, $maxBytes, [$contentType, ...$lines], max(1, min(self::LONGEST_WAIT, $timeoutSeconds)));
    }

    /**
     * A GET, or with `$body` a POST of it with `$headers`.
     *
     * @param  list<string>  $headers
     */
    private function request(string $url, ?string $body, int $maxBytes, array $headers = [], ?int $timeoutSeconds = null): PublicResponse
    {
        $timeout = $timeoutSeconds ?? $this->timeoutSeconds;

        if (! str_starts_with(strtolower($url), 'https://')) {
            return PublicResponse::none();
        }

        try {
            $address = $this->guard->address($url, allowPrivateNetwork: false);
        } catch (UnsafeDestination) {
            return PublicResponse::none();
        }

        $handle = function_exists('curl_init') ? curl_init($url) : false;

        if (! $handle instanceof CurlHandle) {
            return PublicResponse::none();
        }

        $parts = parse_url($url);
        $host = is_array($parts) ? trim($parts['host'] ?? '', '[]') : '';
        $port = is_array($parts) ? ($parts['port'] ?? 443) : 443;
        $pinned = str_contains($address, ':') ? "[{$address}]" : $address;
        $answer = '';
        $tooLarge = false;

        $options = [
            CURLOPT_HTTPHEADER => ['User-Agent: Croon/' . Application::VERSION, 'Accept: */*', ...$headers],
            CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            // Never through a proxy from the environment, which would
            // resolve the host again on its own.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => min($timeout, $this->timeoutSeconds),
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_NOSIGNAL => true,
            // Returning fewer bytes than given stops the transfer.
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $piece) use ($maxBytes, &$answer, &$tooLarge): int {
                if (strlen($answer) + strlen($piece) > $maxBytes) {
                    $tooLarge = true;

                    return 0;
                }

                $answer .= $piece;

                return strlen($piece);
            },
        ];

        if ($body !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        curl_setopt_array($handle, $options);

        $done = curl_exec($handle);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $connected = curl_getinfo($handle, CURLINFO_PRIMARY_IP);

        if ($done === false || $tooLarge || $status <= 0 || $connected === '' || inet_pton($connected) !== inet_pton($address)) {
            return PublicResponse::none();
        }

        return new PublicResponse($status, $answer);
    }
}
