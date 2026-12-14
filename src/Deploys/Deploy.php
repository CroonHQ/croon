<?php

declare(strict_types=1);

namespace Croon\Deploys;

use Croon\Webhooks\PayloadFormat;
use Croon\Webhooks\Webhook;
use Croon\Webhooks\WebhookEvent;
use Croon\Webhooks\WebhookKind;

/**
 * A site's rebuild: a build hook (Vercel, Netlify, Cloudflare Pages, or
 * any URL) called with an empty POST when someone runs it, and, with
 * `runOnPublish`, whenever what sites see changes, `PUBLISH_WAIT_SECONDS`
 * after the first change so a burst makes one build. It is stored and
 * sent as a webhook of kind `deploy` (`toWebhook()`), so its URL is
 * encrypted, and its runs queued and retried, exactly as a webhook's.
 */
final readonly class Deploy
{
    /** How long a run on publish waits for more changes before it goes. */
    public const int PUBLISH_WAIT_SECONDS = 30;

    /**
     * @param  string|null  $url  null only while unreadable (encrypted by another installation)
     */
    public function __construct(
        public string $id,
        public string $name,
        public ?string $url,
        public string $urlDisplay,
        public bool $allowPrivateNetwork,
        public bool $urlUnreadable,
        public string $createdAt,
        public string $updatedAt,
        public bool $runOnPublish = false,
    ) {}

    /**
     * The changes a deploy that runs on every publish runs for: every
     * change to what sites see, scheduled publications included, as the
     * pending changes count them.
     *
     * @return list<WebhookEvent>
     */
    public static function publishEvents(): array
    {
        return [WebhookEvent::RecordPublished, WebhookEvent::RecordUnpublished, WebhookEvent::RecordDeleted, WebhookEvent::RecordRewritten, WebhookEvent::RecordMoved];
    }

    /**
     * The deploy a webhook of kind `deploy` stores: it runs on every
     * publish when it stores the events for it.
     */
    public static function fromWebhook(Webhook $webhook): self
    {
        return new self(
            id: $webhook->id,
            name: $webhook->name,
            url: $webhook->url,
            urlDisplay: $webhook->urlDisplay,
            allowPrivateNetwork: $webhook->allowPrivateNetwork,
            urlUnreadable: in_array(Webhook::URL, $webhook->unreadable, true),
            createdAt: $webhook->createdAt,
            updatedAt: $webhook->updatedAt,
            runOnPublish: $webhook->events !== [],
        );
    }

    /**
     * The webhook that stores and calls it: an empty body, and the publish
     * events with their wait when it runs on every publish, none otherwise.
     */
    public function toWebhook(): Webhook
    {
        return new Webhook(
            id: $this->id,
            name: $this->name,
            url: $this->url,
            urlDisplay: $this->urlDisplay,
            events: $this->runOnPublish ? self::publishEvents() : [],
            models: [],
            payload: PayloadFormat::Empty,
            secret: null,
            secretSet: false,
            headers: [],
            allowPrivateNetwork: $this->allowPrivateNetwork,
            enabled: true,
            debounceSeconds: $this->runOnPublish ? self::PUBLISH_WAIT_SECONDS : 0,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
            unreadable: $this->urlUnreadable ? [Webhook::URL] : [],
            kind: WebhookKind::Deploy,
        );
    }

    /**
     * Its settings, with the URL masked (`Webhook::mask()`): the full URL
     * never leaves the server.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => $this->urlDisplay,
            'allowPrivateNetwork' => $this->allowPrivateNetwork,
            'runOnPublish' => $this->runOnPublish,
            'urlUnreadable' => $this->urlUnreadable,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
        ];
    }
}
