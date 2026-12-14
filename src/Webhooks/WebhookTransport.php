<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * Sends a webhook's request. Croon's own interface, so tests send to a
 * fake and the transport can change without touching the delivery logic.
 */
interface WebhookTransport
{
    /**
     * POSTs `$body` to `$url`, connecting to `$address` (the IP address the
     * URL guard checked, so DNS cannot answer differently in between) and
     * never following redirects.
     *
     * @param  array<string, string>  $headers
     */
    public function post(string $url, string $address, array $headers, string $body, int $timeoutSeconds): HttpResult;
}
