<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * A URL called when content or structure changes, with the events and
 * models it is called for. Its URL, signing secret, and custom header
 * values are held decrypted here and never leave the server: `toArray()`
 * shows the URL masked (scheme, host, and `/…` for the rest, since build
 * hook URLs carry their key in the path), says whether a secret is set,
 * and names the headers. `unreadable` lists what was encrypted by another
 * installation (a restored backup) and must be entered again (`url`,
 * `secret`, `headers`); until then the stored values stay as they are.
 */
final readonly class Webhook
{
    public const string URL = 'url';

    public const string SECRET = 'secret';

    public const string HEADERS = 'headers';

    /**
     * @param  string|null  $url  null only while unreadable
     * @param  list<WebhookEvent>  $events
     * @param  list<string>  $models  model IDs, empty for every model
     * @param  bool  $secretSet  whether a secret is stored, readable or not
     * @param  array<string, string>  $headers  value by header name ('' while unreadable)
     * @param  list<string>  $unreadable  `url`, `secret`, `headers`
     * @param  WebhookKind  $kind  a webhook, or a deploy's build hook
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $url,
        public string $urlDisplay,
        public array $events,
        public array $models,
        public PayloadFormat $payload,
        public ?string $secret,
        public bool $secretSet,
        public array $headers,
        public bool $allowPrivateNetwork,
        public bool $enabled,
        public int $debounceSeconds,
        public string $createdAt,
        public string $updatedAt,
        public array $unreadable = [],
        public WebhookKind $kind = WebhookKind::Webhook,
    ) {}

    /**
     * Whether a change of a record of `$modelId` with `$event` calls it.
     */
    public function wants(WebhookEvent $event, ?string $modelId): bool
    {
        // A deploy stores events only when it runs on every publish.
        if (! $this->enabled || ! in_array($event, $this->events, true)) {
            return false;
        }

        return $modelId === null || $this->models === [] || in_array($modelId, $this->models, true);
    }

    /**
     * The same webhook, enabled or disabled as of `$updatedAt`.
     */
    public function withEnabled(bool $enabled, string $updatedAt): self
    {
        return new self(
            id: $this->id,
            name: $this->name,
            url: $this->url,
            urlDisplay: $this->urlDisplay,
            events: $this->events,
            models: $this->models,
            payload: $this->payload,
            secret: $this->secret,
            secretSet: $this->secretSet,
            headers: $this->headers,
            allowPrivateNetwork: $this->allowPrivateNetwork,
            enabled: $enabled,
            debounceSeconds: $this->debounceSeconds,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt,
            unreadable: $this->unreadable,
            kind: $this->kind,
        );
    }

    /**
     * A URL as lists and the operation log show it: scheme, host, and port,
     * and `/…` when it has a path or query.
     */
    public static function mask(string $url): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '…';
        }

        $host = str_contains($parts['host'], ':') && ! str_starts_with($parts['host'], '[') ? "[{$parts['host']}]" : $parts['host'];
        $rest = ($parts['path'] ?? '') . (isset($parts['query']) ? '?' : '');

        return strtolower($parts['scheme']) . '://' . strtolower($host) . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($rest === '' || $rest === '/' ? '' : '/…');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->urlDisplay,
            'events' => array_map(static fn(WebhookEvent $event): string => $event->value, $this->events),
            'models' => $this->models,
            'payload' => $this->payload->value,
            'secret' => $this->secretSet,
            'headers' => array_keys($this->headers),
            'allowPrivateNetwork' => $this->allowPrivateNetwork,
            'enabled' => $this->enabled,
            'debounceSeconds' => $this->debounceSeconds,
            'unreadable' => $this->unreadable,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
