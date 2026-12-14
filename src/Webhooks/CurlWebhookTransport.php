<?php

declare(strict_types=1);

namespace Croon\Webhooks;

use CurlHandle;

/**
 * Sends webhook requests with PHP's curl extension, which shared hosts
 * offer almost everywhere. Connects to the address the URL guard checked
 * (`CURLOPT_RESOLVE`), never through a proxy, refuses an answer from any
 * other address (`address_mismatch`), follows no redirect, and keeps only
 * the start of the response body.
 */
final readonly class CurlWebhookTransport implements WebhookTransport
{
    private const int CURLE_OPERATION_TIMEDOUT = 28;

    public function post(string $url, string $address, array $headers, string $body, int $timeoutSeconds): HttpResult
    {
        if (! function_exists('curl_init')) {
            return new HttpResult(null, 0, error: 'no_http_client');
        }

        $parts = parse_url($url);
        $host = is_array($parts) ? trim($parts['host'] ?? '', '[]') : '';
        $port = is_array($parts) ? ($parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'http' ? 80 : 443)) : 443;
        $pinned = str_contains($address, ':') ? "[{$address}]" : $address;
        $excerpt = '';
        $lines = [];

        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $handle = curl_init($url);

        if (! $handle instanceof CurlHandle) {
            return new HttpResult(null, 0, error: 'no_http_client');
        }

        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [...$lines, 'Expect:'],
            CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"],
            CURLOPT_FOLLOWLOCATION => false,
            // Never through a proxy from the environment, which would
            // resolve the host again on its own.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $data) use (&$excerpt): int {
                if (strlen($excerpt) < HttpResult::EXCERPT_BYTES) {
                    $excerpt .= substr($data, 0, HttpResult::EXCERPT_BYTES - strlen($excerpt));
                }

                return strlen($data);
            },
        ]);

        $started = hrtime(true);
        $sent = curl_exec($handle);
        $duration = intdiv(hrtime(true) - $started, 1_000_000);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($handle);
        $connected = curl_getinfo($handle, CURLINFO_PRIMARY_IP);

        // Whatever happened, a connection to another address than the one
        // checked is refused (and its answer ignored).
        if ($connected !== '' && inet_pton($connected) !== inet_pton($address)) {
            return new HttpResult(null, $duration, error: 'address_mismatch');
        }

        if ($sent === false || $errno !== 0) {
            return new HttpResult(null, $duration, error: $errno === self::CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'connection_failed');
        }

        return new HttpResult($status > 0 ? $status : null, $duration, $excerpt);
    }
}
