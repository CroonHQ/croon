<?php

declare(strict_types=1);

namespace Croon\Operations\Deploys;

use Croon\Auth\Permission;
use Croon\Deploys\Deploy;
use Croon\Deploys\DeployReportKey;
use Croon\Deploys\DeployRepository;
use Croon\Operations\Operation;
use Croon\Operations\ResourceNotFound;
use Croon\Validation\ValidationFailed;
use Croon\Webhooks\UnsafeDestination;
use Croon\Webhooks\UrlGuard;
use Croon\Webhooks\WebhookQueue;

/**
 * Base of the deploy operations. Configuring a deploy sets an address the
 * server calls, so it needs the project permission (admins); running one
 * and reading where they stand need only `deploys.trigger`, which those
 * operations declare instead.
 */
abstract readonly class DeployOperation implements Operation
{
    public function __construct(
        protected DeployRepository $deploys,
        protected WebhookQueue $queue,
        protected UrlGuard $guard,
        protected string $secret,
    ) {}

    public function permission(): Permission
    {
        return Permission::ManageProject;
    }

    /**
     * @throws ResourceNotFound
     */
    protected function deploy(string $id): Deploy
    {
        return $this->deploys->find($id) ?? throw new ResourceNotFound(sprintf('Deploy "%s" does not exist.', $id));
    }

    /**
     * Checks that a new URL resolves to an address the deploy may call,
     * as webhooks do; other changes never wait on DNS.
     *
     * @throws ValidationFailed
     */
    protected function check(Deploy $deploy): void
    {
        try {
            if ($deploy->url !== null) {
                $this->guard->address($deploy->url, $deploy->allowPrivateNetwork);
            }
        } catch (UnsafeDestination $exception) {
            throw new ValidationFailed(['url' => $exception->reason]);
        }
    }

    /**
     * A deploy as `deploys.list` shows it: its settings (the URL masked),
     * how many changes wait for it, its latest run, its report address
     * (`reportPath`, from the installation's root, admins only: it records
     * builds for anyone who has it), and when its site last reported a
     * build (`lastReportAt`).
     *
     * @return array<string, mixed>
     */
    protected function listed(Deploy $deploy): array
    {
        $status = $this->deploys->status($deploy);

        return $deploy->toArray() + [
            'pendingChanges' => $status['pendingChanges'],
            'lastRun' => $status['lastRun'],
            'reported' => $status['reported'],
            'reportPath' => DeployReportKey::path($this->secret, $deploy->id),
            'lastReportAt' => $this->deploys->lastReportAt($deploy),
        ];
    }
}
