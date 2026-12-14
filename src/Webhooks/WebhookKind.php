<?php

declare(strict_types=1);

namespace Croon\Webhooks;

/**
 * What a row of `webhooks` is: a webhook, set up in Integrations ›
 * Webhooks and called for the events it chose, or the build hook of a
 * deploy (`Croon\Deploys`), which shares the webhooks' storage,
 * encryption, queue, and sending but is managed by its own operations and
 * called when someone runs it, or on every publish when it is set to.
 */
enum WebhookKind: string
{
    case Webhook = 'webhook';
    case Deploy = 'deploy';
}
