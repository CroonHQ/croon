<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Deletes a webhook (`id`) with its deliveries, those still waiting too.
 */
final readonly class DeleteWebhook extends WebhookOperation
{
    public function name(): string
    {
        return 'webhooks.delete';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes a webhook with its deliveries, those still waiting too.',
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
        $webhook = $this->webhook($input->id);
        $this->webhooks->delete($webhook->id);

        return ['deleted' => $webhook->id];
    }
}
