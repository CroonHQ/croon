<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * Where a delivery stands: waiting for its next attempt, being sent by a
 * request now, delivered, or given up after its last attempt.
 */
enum DeliveryStatus: string
{
    case Pending = 'pending';
    case Sending = 'sending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
}
