<?php

declare(strict_types=1);

namespace Croon\Operations\Deploys;

use Croon\Auth\Permission;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Runs a deploy (`id`) now: its build hook is called right after the
 * response, retried like a webhook's delivery if it fails. A run not
 * attempted yet (a double click) is reused rather than queued twice.
 * Needs only `deploys.trigger`.
 */
final readonly class RunDeploy extends DeployOperation
{
    public function name(): string
    {
        return 'deploys.run';
    }

    public function permission(): Permission
    {
        return Permission::TriggerDeploys;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Runs a deploy now: its build hook is called right after the response and retried if it fails. A run not attempted yet is reused rather than queued twice.',
            Shape::object([
                'id' => Shape::uuid('ID of the deploy.'),
            ]),
        );
    }

    public function parse(array $input): DeployIdInput
    {
        return DeployIdInput::parse($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof DeployIdInput);
        $deploy = $this->deploy($input->id);
        $this->queue->run($deploy->toWebhook());

        return ['deploy' => $this->deploys->status($deploy)];
    }
}
