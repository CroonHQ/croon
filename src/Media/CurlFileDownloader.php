<?php

declare(strict_types=1);

namespace Croon\Media;

use Croon\Application;
use CurlHandle;
use RuntimeException;

/**
 * Downloads files with PHP's curl extension, as webhooks are sent
 * (`CurlWebhookTransport`): to the address the URL guard checked
 * (`CURLOPT_RESOLVE`), never through a proxy, refusing an answer from any
 * other address, over HTTPS only, and following no redirect. The body goes to disk piece
 * by piece and stops at the caller's limit, so a server can fill neither
 * the memory nor the disk.
 */
final readonly class CurlFileDownloader implements FileDownloader
{
    private const int CURLE_OPERATION_TIMEDOUT = 28;

    public function download(string $url, string $address, string $path, int $maxBytes, int $timeoutSeconds): Download
    {
        $handle = function_exists('curl_init') ? curl_init($url) : false;

        if (! $handle instanceof CurlHandle) {
            return new Download(null, error: 'no_http_client');
        }

        $file = fopen($path, 'wb');

        if ($file === false) {
            throw new RuntimeException(sprintf('Could not write %s.', $path));
        }

        $parts = parse_url($url);
        $host = is_array($parts) ? trim($parts['host'] ?? '', '[]') : '';
        $port = is_array($parts) ? ($parts['port'] ?? 443) : 443;
        $pinned = str_contains($address, ':') ? "[{$address}]" : $address;
        $received = 0;
        $tooLarge = false;

        curl_setopt_array($handle, [
            CURLOPT_HTTPHEADER => ['User-Agent: Croon/' . Application::VERSION, 'Accept: */*'],
            CURLOPT_RESOLVE => ["{$host}:{$port}:{$pinned}"],
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            // Never through a proxy from the environment, which would
            // resolve the host again on its own.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => min(5, $timeoutSeconds),
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_NOSIGNAL => true,
            // Returning fewer bytes than given stops the transfer.
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $piece) use ($file, $maxBytes, &$received, &$tooLarge): int {
                $received += strlen($piece);

                if ($received > $maxBytes) {
                    $tooLarge = true;

                    return 0;
                }

                return (int) fwrite($file, $piece);
            },
        ]);

        try {
            $done = curl_exec($handle);
        } finally {
            fclose($file);
        }

        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $redirect = curl_getinfo($handle, CURLINFO_REDIRECT_URL);
        $connected = curl_getinfo($handle, CURLINFO_PRIMARY_IP);

        // Whatever happened, a connection to another address than the one
        // checked is refused (and its answer ignored).
        if ($connected !== '' && inet_pton($connected) !== inet_pton($address)) {
            return new Download(null, error: 'unreachable');
        }

        if ($tooLarge) {
            return new Download(null, error: 'too_large');
        }

        if ($done === false || curl_errno($handle) !== 0) {
            return new Download(null, error: curl_errno($handle) === self::CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'unreachable');
        }

        return new Download($status > 0 ? $status : null, is_string($redirect) && $redirect !== '' ? $redirect : null);
    }
}
