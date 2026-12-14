<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Webhooks\DeliveryStatus;

/**
 * Sends the events of a finished delivery (`id`) again, as a new delivery
 * tried once right after the response. A delivery still pending or being
 * sent is refused (`not_finished`): it goes out on its own.
 */
final readonly class RedeliverWebhook extends WebhookOperation
{
    public function name(): string
    {
        return 'webhooks.redeliver';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Sends the events of a finished delivery again as a new delivery, tried once. Refuses a delivery still pending or being sent (`not_finished`).',
            Shape::object([
                'id' => Shape::uuid('ID of the delivery, from `webhooks.deliveries`.'),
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
        $delivery = $this->deliveries->find($input->id) ?? throw new ResourceNotFound(sprintf('Delivery "%s" does not exist.', $input->id));
        $this->webhook($delivery->webhookId);

        if ($delivery->status === DeliveryStatus::Pending || $delivery->status === DeliveryStatus::Sending) {
            throw new OperationConflict('not_finished');
        }

        return ['delivery' => $this->queue->redeliver($delivery)->toArray()];
    }
}
