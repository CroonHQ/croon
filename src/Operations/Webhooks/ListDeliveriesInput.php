<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

/**
 * Which deliveries `webhooks.deliveries` lists.
 */
final readonly class ListDeliveriesInput
{
    public function __construct(
        public ?string $webhookId,
        public int $limit,
    ) {}
}
