<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Queues a test delivery for a webhook (`id`), a `webhook.test` event, even
 * while it is disabled. It is sent right after the response and tried once;
 * `webhooks.deliveries` shows how it went.
 */
final readonly class TestWebhook extends WebhookOperation
{
    public function name(): string
    {
        return 'webhooks.test';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Queues a `webhook.test` delivery for a webhook, even while it is disabled; `webhooks.deliveries` shows how it went.',
            Shape::object([
                'id' => Shape::uuid('ID of the webhook.'),
            ]),
        );
    }

    public function parse(array $input): WebhookIdInput
    {
        return WebhookIdInput::parse($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof WebhookIdInput);

        return ['delivery' => $this->queue->test($this->webhook($input->id))->toArray()];
    }
}
