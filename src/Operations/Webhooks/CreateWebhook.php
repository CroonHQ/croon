<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Operations\Description;
use Croon\Operations\MasksLoggedInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use Croon\Webhooks\PayloadFormat;
use Croon\Webhooks\Webhook;

/**
 * Creates a webhook: `name`, `url`, `events`, and optionally `models` (IDs;
 * none for every model), `payload` (`json` or `empty`), `secret` (to sign
 * requests, at least 16 characters), `headers` (`[{name, value}]`),
 * `allowPrivateNetwork`, `enabled` (default true), and `debounceSeconds`
 * (0 to 60, default 10). The URL is checked as it would be called.
 */
final readonly class CreateWebhook extends WebhookOperation implements MasksLoggedInput
{
    public function name(): string
    {
        return 'webhooks.create';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Creates a webhook that sends changes to what sites see to an outside address. The URL is checked as it would be called and refused when unsafe.',
            Shape::object([
                'name' => Shape::string('Name of the webhook.', maxLength: 100),
                'url' => Shape::string('Address Croon calls; checked as it would be called and never shown again.', maxLength: 2000),
                'events' => Shape::list('Events that trigger it, at least one.', Shape::enum('Event name.', ['record.published', 'record.unpublished', 'record.deleted', 'record.rewritten', 'record.moved', 'schema.changed'])),
                'models' => Shape::list('IDs of the models it fires for; empty for every model.', Shape::string('Model ID.'))->optional(),
                'payload' => Shape::enum('What the request body holds: the event as JSON, or nothing.', ['json', 'empty'])->optional(),
                'secret' => Shape::string('Secret to sign requests with, at least 16 characters; null removes it.', maxLength: 255)->nullable()->optional(),
                'headers' => Shape::list('Custom request headers, up to 10; names are unique and not reserved.', Shape::object(['name' => Shape::string('Header name.'), 'value' => Shape::string('Header value.', maxLength: 1000)]))->optional(),
                'allowPrivateNetwork' => Shape::boolean('True lets the URL point to a private network address. False by default.')->optional(),
                'enabled' => Shape::boolean('Whether it fires. True by default.')->optional(),
                'debounceSeconds' => Shape::integer('Seconds to gather changes before sending. 10 by default.', 0, 60)->optional(),
            ]),
        );
    }

    public function parse(array $input): WebhookInput
    {
        return WebhookInput::parse($input, false, $this->guard);
    }

    public function loggedInput(array $input): array
    {
        return WebhookInput::masked($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof WebhookInput);
        $now = Timestamp::format($context->now);
        $blank = new Webhook(Uuid::v7(), '', null, '', [], [], PayloadFormat::Json, null, false, [], false, true, WebhookInput::DEFAULT_DEBOUNCE_SECONDS, $now, $now);
        $webhook = $input->applyTo($blank, $now);
        $this->check($webhook, true);
        $this->webhooks->save($webhook, $context->actor->id);

        return ['webhook' => $webhook->toArray()];
    }
}
