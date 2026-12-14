<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Webhooks\Webhook;
use Croon\Webhooks\WebhookEvent;
use Croon\Webhooks\WebhookKind;

/**
 * Lists the webhooks, by name, without their secrets or header values,
 * with the events a webhook may choose.
 */
final readonly class ListWebhooks extends WebhookOperation
{
    public function name(): string
    {
        return 'webhooks.list';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the webhooks by name, without their secrets or header values, with the events a webhook may choose.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return [
            'webhooks' => array_map(static fn(Webhook $webhook): array => $webhook->toArray(), $this->webhooks->all(WebhookKind::Webhook)),
            'events' => array_map(static fn(WebhookEvent $event): string => $event->value, WebhookEvent::selectable()),
        ];
    }
}
