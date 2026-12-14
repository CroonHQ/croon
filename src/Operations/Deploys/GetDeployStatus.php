<?php

declare(strict_types=1);

namespace Croon\Operations\Deploys;

use Croon\Auth\Permission;
use Croon\Deploys\Deploy;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * What the panel's "Deploy site" button shows, for those who may run
 * deploys: each deploy's name, how many changes wait for it, its latest
 * run, and whether its site reports its builds. Never their URLs or
 * report addresses.
 */
final readonly class GetDeployStatus extends DeployOperation
{
    public function name(): string
    {
        return 'deploys.status';
    }

    public function permission(): Permission
    {
        return Permission::TriggerDeploys;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Returns each deploy\'s name, how many changes wait for it, its latest run (from its build hook, or from what the site\'s build reported), and whether its site reports builds; never its URL. Needs only the permission to run deploys.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return ['deploys' => array_map(fn(Deploy $deploy): array => $this->deploys->status($deploy), $this->deploys->all())];
    }
}
