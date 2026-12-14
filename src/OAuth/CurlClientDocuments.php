<?php

declare(strict_types=1);

namespace Croon\OAuth;

use Croon\Application;
use CurlHandle;

/**
 * Reads client metadata documents with PHP's curl extension, as webhooks
 * are sent: to the address the URL guard checked (`CURLOPT_RESOLVE`),
 * never through a proxy, following no redirect, refusing an answer from
 * any other address, and stopping at the size and time a small JSON
 * document needs. It names itself, since hosts that filter automated
 * requests often refuse one that does not.
 */
final readonly class CurlClientDocuments implements ClientDocuments
{
    private const int TIMEOUT_SECONDS = 5;

    public function fetch(string $url, string $address): ?string
    {
        $handle = function_exists('curl_init') ? curl_init($url) : false;

        if (! $handle instanceof CurlHandle) {
            return null;
        }

        $parts = parse_url($url);
        $host = is_array($parts) ? trim($parts['host'] ?? '', '[]') : '';
        $port = is_array($parts) ? ($parts['port'] ?? 443) : 443;
        $pinned = str_contains($address, ':') ? "[{$address}]" : $address;
        $body = '';

        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: Croon/' . Application::VERSION],
            CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $data) use (&$body): int {
                $body .= $data;

                // Returning less than was given stops the transfer.
                return strlen($body) > self::MAX_BYTES ? 0 : strlen($data);
            },
        ]);

        $done = curl_exec($handle);
        $connected = curl_getinfo($handle, CURLINFO_PRIMARY_IP);
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if ($done === false || $status !== 200 || $connected === '' || inet_pton($connected) !== inet_pton($address)) {
            return null;
        }

        return $body;
    }
}
