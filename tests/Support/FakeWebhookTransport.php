<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Webhooks\HttpResult;
use Croon\Webhooks\WebhookTransport;

/**
 * A webhook transport that records requests instead of sending them, and
 * answers with the results a test queued (200 once they run out).
 */
final class FakeWebhookTransport implements WebhookTransport
{
    /** @var list<array{url: string, address: string, headers: array<string, string>, body: string, timeout: int}> */
    public array $requests = [];

    /** @var list<HttpResult> */
    private array $results = [];

    public function answer(HttpResult ...$results): void
    {
        $this->results = array_values([...$this->results, ...$results]);
    }

    public function post(string $url, string $address, array $headers, string $body, int $timeoutSeconds): HttpResult
    {
        $this->requests[] = ['url' => $url, 'address' => $address, 'headers' => $headers, 'body' => $body, 'timeout' => $timeoutSeconds];

        return array_shift($this->results) ?? new HttpResult(200, 12, 'ok');
    }
}
