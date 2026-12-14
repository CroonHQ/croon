<?php

declare(strict_types=1);

namespace Croon\Operations\Deploys;

use Croon\Deploys\Deploy;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Lists the deploys, by name, with their settings (the URL masked), how
 * many changes wait for each, its latest run, and its report address.
 */
final readonly class ListDeploys extends DeployOperation
{
    public function name(): string
    {
        return 'deploys.list';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the deploys by name with their settings (the URL masked), how many changes wait for each, its latest run, and its report address (`reportPath`), which a site\'s build calls with `started`, `succeeded`, or `failed`.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        return ['deploys' => array_map(fn(Deploy $deploy): array => $this->listed($deploy), $this->deploys->all())];
    }
}
