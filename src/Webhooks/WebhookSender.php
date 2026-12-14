<?php

declare(strict_types=1);

namespace Croon\Webhooks;

use Croon\Application;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use DateInterval;

/**
 * Sends queued deliveries without workers or cron: after a response, the
 * request sends what is due, a few at most, so retries go out with
 * ordinary traffic. Where the response is already finished (PHP-FPM's
 * `fastcgi_finish_request()`, LiteSpeed's equivalent), the request that
 * queued a delivery first waits out its debounce, up to what its time
 * budget allows; elsewhere a waiting delivery goes with a later request.
 * All of it fits `BUDGET_SECONDS`, sleep included, so a shared host's
 * PHP workers are never held long.
 *
 * Delivery is at least once: a request that dies after sending leaves its
 * claim to run out, and the delivery is sent again, the lost attempt
 * counted. A failed attempt is retried with exponential backoff (1, 4,
 * 16, 64, and 256 minutes) up to `MAX_ATTEMPTS`; tests and redeliveries
 * are tried once.
 */
final readonly class WebhookSender
{
    public const int MAX_ATTEMPTS = 6;

    /** The most one request spends after its response, waiting included. */
    public const int BUDGET_SECONDS = 20;

    /** Timeouts of one attempt where the response is finished, and where it is not. */
    public const int DETACHED_TIMEOUT_SECONDS = 10;

    public const int ATTACHED_TIMEOUT_SECONDS = 3;

    /** How long a claimed delivery stays claimed if its request dies. */
    private const int LEASE_SECONDS = 120;

    private const int BACKOFF_BASE_SECONDS = 60;

    /** Errors that sending again cannot fix: the delivery fails at once. */
    private const array PERMANENT_ERRORS = ['invalid', 'https_required', 'credentials', 'private_network', 'secrets_unreadable', 'webhook_disabled', 'webhook_deleted', 'no_http_client', 'address_mismatch', 'lease_expired'];

    public function __construct(
        private WebhookRepository $webhooks,
        private DeliveryRepository $deliveries,
        private UrlGuard $guard,
        private WebhookTransport $transport,
        private Clock $clock,
    ) {}

    /**
     * The work after a response: wait for the deliveries this request
     * created when the response is already finished (`$detached`), then send
     * what is due, within `BUDGET_SECONDS`.
     *
     * @param  list<string>  $created
     * @param  callable(int): void  $sleep
     */
    public function afterResponse(array $created, bool $detached, callable $sleep): void
    {
        $deadline = $this->clock->now()->getTimestamp() + self::BUDGET_SECONDS;
        $timeout = $detached ? self::DETACHED_TIMEOUT_SECONDS : self::ATTACHED_TIMEOUT_SECONDS;

        if ($detached) {
            $wait = $this->secondsUntilDue($created);

            // Waiting longer than the budget leaves for one attempt is
            // pointless: the delivery goes with a later request instead.
            if ($wait > 0 && $wait <= self::BUDGET_SECONDS - $timeout) {
                $sleep($wait);
            }
        }

        $this->deliverDue($detached ? 5 : 2, $timeout, $deadline);
    }

    /**
     * Seconds until the first of these deliveries is due; 0 when one is
     * due now or none is pending.
     *
     * @param  list<string>  $ids
     */
    public function secondsUntilDue(array $ids): int
    {
        $due = $this->deliveries->firstDue($ids);

        if ($due === null) {
            return 0;
        }

        return max(0, Timestamp::parse($due)->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    /**
     * Attempts up to `$limit` due deliveries, starting none that could end
     * after `$deadline` (a Unix time), and answers how many it attempted.
     */
    public function deliverDue(int $limit, int $timeoutSeconds, ?int $deadline = null): int
    {
        $sent = 0;

        foreach ($this->deliveries->due(Timestamp::format($this->clock->now()), $limit) as $id) {
            if ($deadline !== null && $this->clock->now()->getTimestamp() + $timeoutSeconds > $deadline) {
                break;
            }

            if ($this->attempt($id, $timeoutSeconds) !== null) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Claims and sends one delivery, and saves the outcome; null when
     * another request has it or it is not due. A delivery whose claims ran
     * out until it used its attempts fails (`lease_expired`) unsent.
     */
    public function attempt(string $id, int $timeoutSeconds): ?Delivery
    {
        $now = $this->clock->now();
        $claimed = $this->deliveries->claim(
            $id,
            Timestamp::format($now),
            Timestamp::format($now->add(new DateInterval('PT' . self::LEASE_SECONDS . 'S'))),
        );
        $delivery = $claimed ? $this->deliveries->find($id) : null;

        if ($delivery === null) {
            return null;
        }

        $webhook = $this->webhooks->find($delivery->webhookId);
        $allowed = $delivery->test || $delivery->redeliveryOf !== null ? 1 : self::MAX_ATTEMPTS;

        if ($delivery->attempts >= $allowed) {
            $result = new HttpResult(null, 0, error: 'lease_expired');
        } elseif ($webhook === null) {
            $result = new HttpResult(null, 0, error: 'webhook_deleted');
        } elseif ($webhook->url === null || $webhook->unreadable !== []) {
            $result = new HttpResult(null, 0, error: 'secrets_unreadable');
        } elseif (! $webhook->enabled && ! $delivery->test) {
            $result = new HttpResult(null, 0, error: 'webhook_disabled');
        } else {
            $result = $this->send($webhook, $webhook->url, $delivery, $timeoutSeconds);
        }

        $finished = $this->outcome($delivery, $result);
        $this->deliveries->finishAttempt($finished);

        return $finished;
    }

    private function send(Webhook $webhook, string $url, Delivery $delivery, int $timeoutSeconds): HttpResult
    {
        try {
            $address = $this->guard->address($url, $webhook->allowPrivateNetwork);
        } catch (UnsafeDestination $exception) {
            return new HttpResult(null, 0, error: $exception->reason);
        }

        $body = $webhook->payload === PayloadFormat::Json
            ? json_encode([
                'delivery' => $delivery->id,
                'webhook' => ['id' => $webhook->id, 'name' => $webhook->name],
                'events' => $delivery->events,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : '';
        $timestamp = $this->clock->now()->getTimestamp();
        $headers = [
            ...$webhook->headers,
            'User-Agent' => 'Croon/' . Application::VERSION,
            'X-Croon-Delivery' => $delivery->id,
            'X-Croon-Event' => implode(', ', $delivery->eventNames()),
            Signature::TIMESTAMP_HEADER => (string) $timestamp,
        ];

        if ($body !== '') {
            $headers['Content-Type'] = 'application/json';
        }

        if ($webhook->secret !== null) {
            $headers[Signature::HEADER] = Signature::sign($webhook->secret, $timestamp, $body);
        }

        return $this->transport->post($url, $address, $headers, $body, $timeoutSeconds);
    }

    /**
     * The delivery after an attempt: succeeded, failed for good, or pending
     * its next try.
     */
    private function outcome(Delivery $delivery, HttpResult $result): Delivery
    {
        $now = $this->clock->now();
        // A delivery that ran out of claims was counted as each claim ran out.
        $attempts = $result->error === 'lease_expired' ? $delivery->attempts : $delivery->attempts + 1;
        $once = $delivery->test || $delivery->redeliveryOf !== null;
        $error = $result->error ?? ($result->succeeded() ? null : 'http_error');
        $retry = $error !== null && ! $once && $attempts < self::MAX_ATTEMPTS && ! in_array($error, self::PERMANENT_ERRORS, true);
        $delay = self::BACKOFF_BASE_SECONDS * 4 ** ($attempts - 1);
        $excerpt = $result->excerpt === '' ? null : mb_substr(mb_scrub($result->excerpt, 'UTF-8'), 0, HttpResult::EXCERPT_BYTES);

        return new Delivery(
            id: $delivery->id,
            webhookId: $delivery->webhookId,
            events: $delivery->events,
            test: $delivery->test,
            redeliveryOf: $delivery->redeliveryOf,
            status: match (true) {
                $error === null => DeliveryStatus::Succeeded,
                $retry => DeliveryStatus::Pending,
                default => DeliveryStatus::Failed,
            },
            attempts: $attempts,
            dueAt: $retry ? Timestamp::format($now->add(new DateInterval("PT{$delay}S"))) : $delivery->dueAt,
            leaseUntil: null,
            statusCode: $result->statusCode,
            durationMs: $result->durationMs,
            responseExcerpt: $excerpt,
            error: $error,
            createdAt: $delivery->createdAt,
            lastAttemptAt: Timestamp::format($now),
        );
    }
}
