<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;
use Croon\Webhooks\Delivery;
use Croon\Webhooks\WebhookKind;

/**
 * The latest deliveries, newest first: of one webhook (`webhookId`) or of
 * all (deploys' runs aside), up to `limit` (1 to 100, default 30), each with its events, status,
 * attempts, and the last attempt's status code, duration, start of the
 * response, and error.
 */
final readonly class ListDeliveries extends WebhookOperation
{
    public function name(): string
    {
        return 'webhooks.deliveries';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the latest webhook deliveries, newest first, with their events, status, attempts, and the last attempt\'s status code, duration, and error.',
            Shape::object([
                'webhookId' => Shape::uuid('Only the deliveries of this webhook; all webhooks when left out.')->optional(),
                'limit' => Shape::integer('How many deliveries to return. 30 by default.', 1, 100)->optional(),
            ]),
        );
    }

    public function parse(array $input): ListDeliveriesInput
    {
        $reader = new Input($input);
        $webhookId = $reader->uuid('webhookId', required: false);
        $limit = $reader->int('limit', 30, 1, 100);
        $reader->validate();

        return new ListDeliveriesInput($webhookId, $limit);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof ListDeliveriesInput);

        return [
            'deliveries' => array_map(
                static fn(Delivery $delivery): array => $delivery->toArray(),
                $this->deliveries->latest($input->webhookId, $input->limit, WebhookKind::Webhook),
            ),
        ];
    }
}
