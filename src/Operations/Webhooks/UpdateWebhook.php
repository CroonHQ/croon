<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Operations\Description;
use Croon\Operations\MasksLoggedInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Support\Timestamp;

/**
 * Changes a webhook (`id`): the keys `webhooks.create` takes, each optional;
 * those left out keep their value. The URL is sent only to change it (it
 * is never shown again), `secret` null removes the secret, and `headers`
 * replaces every custom header (their values are never shown, so changing
 * one means sending them all). Header values are kept only for the address
 * they were saved for, so a URL that changes takes the headers again, or
 * none (`headers: required`). The URL is resolved again only when it or
 * `allowPrivateNetwork` changes.
 */
final readonly class UpdateWebhook extends WebhookOperation implements MasksLoggedInput
{
    public function name(): string
    {
        return 'webhooks.update';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Changes a webhook; keys left out keep their value. `url` is sent only to change it, `secret` null removes the secret, and `headers` replaces every custom header, so send them all. Header values are kept only for the address they were saved for: with a `url` that changes, send `headers` again, or an empty list (`headers: required` otherwise).',
            Shape::object([
                'id' => Shape::uuid('ID of the webhook.'),
                'name' => Shape::string('Name of the webhook.', maxLength: 100)->optional(),
                'url' => Shape::string('Address Croon calls; checked as it would be called and never shown again.', maxLength: 2000)->optional(),
                'events' => Shape::list('Events that trigger it, at least one.', Shape::enum('Event name.', ['record.published', 'record.unpublished', 'record.deleted', 'record.rewritten', 'record.moved', 'schema.changed']))->optional(),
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
        return WebhookInput::parse($input, true, $this->guard);
    }

    public function loggedInput(array $input): array
    {
        return WebhookInput::masked($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof WebhookInput);
        $before = $this->webhook((string) $input->id);
        $webhook = $input->applyTo($before, Timestamp::format($context->now));
        $this->check($webhook, $input->url !== null || $webhook->allowPrivateNetwork !== $before->allowPrivateNetwork);
        $this->webhooks->save($webhook, $context->actor->id);

        return ['webhook' => $webhook->toArray()];
    }
}
