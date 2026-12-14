<?php

declare(strict_types=1);

namespace Croon\Operations\Webhooks;

use Croon\Auth\Permission;
use Croon\Operations\Operation;
use Croon\Operations\ResourceNotFound;
use Croon\Schema\LiveSchema;
use Croon\Validation\ValidationFailed;
use Croon\Webhooks\DeliveryRepository;
use Croon\Webhooks\UnsafeDestination;
use Croon\Webhooks\UrlGuard;
use Croon\Webhooks\Webhook;
use Croon\Webhooks\WebhookEvent;
use Croon\Webhooks\WebhookKind;
use Croon\Webhooks\WebhookQueue;
use Croon\Webhooks\WebhookRepository;

/**
 * Base of the webhook operations. A webhook sends what changes to an outside
 * address and can call into the server's network, so they all need the
 * project permission: admins only.
 */
abstract readonly class WebhookOperation implements Operation
{
    public function __construct(
        protected WebhookRepository $webhooks,
        protected DeliveryRepository $deliveries,
        protected WebhookQueue $queue,
        protected UrlGuard $guard,
        protected LiveSchema $schema,
    ) {}

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    /**
     * A webhook; a deploy's build hook is not one here, since deploys have
     * their own operations.
     *
     * @throws ResourceNotFound
     */
    protected function webhook(string $id): Webhook
    {
        $webhook = $this->webhooks->find($id);

        return $webhook !== null && $webhook->kind === WebhookKind::Webhook
            ? $webhook
            : throw new ResourceNotFound(sprintf('Webhook "%s" does not exist.', $id));
    }

    /**
     * Checks what only a whole webhook can tell: that its models exist and
     * are collections or singletons, or forms when it is called for
     * `record.created` (a form's records are only ever created), and,
     * with `$resolve` (a new URL, or a
     * new private network setting), that its URL resolves to an address it
     * may call. Other changes never wait on DNS.
     *
     * @throws ValidationFailed
     */
    protected function check(Webhook $webhook, bool $resolve): void
    {
        $errors = [];
        $schema = $this->schema->load();

        foreach ($webhook->models as $index => $id) {
            $model = $schema->model($id);

            $fits = $model !== null && ($model->kind->holdsContent()
                || ($model->kind->holdsSubmissions() && in_array(WebhookEvent::RecordCreated, $webhook->events, true)));

            if (! $fits) {
                $errors["models.{$index}"] = 'invalid_reference';
            }
        }

        try {
            if ($resolve && $webhook->url !== null) {
                $this->guard->address($webhook->url, $webhook->allowPrivateNetwork);
            }
        } catch (UnsafeDestination $exception) {
            $errors['url'] = $exception->reason;
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
    }
}
