<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Auth\Permission;
use Croon\Deploys\Deploy;
use Croon\Deploys\DeployRepository;
use Croon\Operations\Description;
use Croon\Operations\Operation;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Support\Timestamp;
use Croon\Support\Uuid;
use Croon\Webhooks\PayloadFormat;
use Croon\Webhooks\Webhook;
use Croon\Webhooks\WebhookKind;
use Croon\Webhooks\WebhookRepository;

/**
 * Moves a webhook used as a build hook (`id`: an empty body and no custom
 * headers) to Deploys, so a deploy is the one place that rebuilds the
 * site: the deploy with the same URL runs on every publish from now on (one
 * is added, named as the webhook, when none has it), and the webhook is
 * disabled, so the site is not built twice. Nothing else changes; the
 * webhook stays, to delete or enable again. Admins only, as webhooks and
 * deploys are configured.
 */
final readonly class MoveWebhookToDeploys implements Operation
{
    public function __construct(
        private WebhookRepository $webhooks,
        private DeployRepository $deploys,
    ) {}

    public function name(): string
    {
        return 'webhooks.moveToDeploys';
    }

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Moves a webhook used as a build hook (an empty body, no custom headers) to Deploys: the deploy with its URL, added if none has it, runs on every publish, and the webhook is disabled. Refused with `not_build_hook` for other webhooks and `url_unreadable` while its URL must be entered again.',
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
        $webhook = $this->webhooks->find($input->id);

        if ($webhook === null || $webhook->kind !== WebhookKind::Webhook) {
            throw new ResourceNotFound(sprintf('Webhook "%s" does not exist.', $input->id));
        }

        if ($webhook->payload !== PayloadFormat::Empty || $webhook->headers !== []) {
            throw new OperationConflict('not_build_hook');
        }

        if ($webhook->url === null || in_array(Webhook::URL, $webhook->unreadable, true)) {
            throw new OperationConflict('url_unreadable');
        }

        $now = Timestamp::format($context->now);
        $existing = null;

        foreach ($this->deploys->all() as $deploy) {
            if ($deploy->url === $webhook->url) {
                $existing = $deploy;

                break;
            }
        }

        $base = $existing ?? new Deploy(Uuid::v7(), $webhook->name, $webhook->url, $webhook->urlDisplay, $webhook->allowPrivateNetwork, false, $now, $now);
        $deploy = new Deploy(
            id: $base->id,
            name: $base->name,
            url: $base->url,
            urlDisplay: $base->urlDisplay,
            allowPrivateNetwork: $base->allowPrivateNetwork,
            urlUnreadable: $base->urlUnreadable,
            createdAt: $base->createdAt,
            updatedAt: $now,
            runOnPublish: true,
        );
        $disabled = $webhook->withEnabled(false, $now);
        $this->deploys->save($deploy, $context->actor->id);
        $this->webhooks->save($disabled, $context->actor->id);

        return ['deploy' => $deploy->toArray(), 'created' => $existing === null, 'webhook' => $disabled->toArray()];
    }
}
