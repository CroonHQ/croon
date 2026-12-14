<?php

declare(strict_types=1);

namespace Croon\Operations\Deploys;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Deletes a deploy (`id`) with its runs, those still waiting too.
 */
final readonly class DeleteDeploy extends DeployOperation
{
    public function name(): string
    {
        return 'deploys.delete';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes a deploy with its runs, those still waiting too.',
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
        $this->deploys->delete($deploy->id);

        return ['deleted' => $deploy->id];
    }
}
