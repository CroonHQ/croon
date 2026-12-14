<?php

declare(strict_types=1);

namespace Croon\Operations\Example;

use Croon\Auth\Permission;
use Croon\Config\SchemaEditing;
use Croon\Example\ExampleRemoval;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Says what this installation has of the example project it may have
 * started with, so the panel offers to remove it, and says what would
 * go, only where there is something to remove.
 */
final readonly class GetExample implements Operation
{
    public function __construct(
        private ExampleRemoval $removal,
        private SchemaEditing $editing,
    ) {}

    public function name(): string
    {
        return 'example.get';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Says whether this installation has the example project (`installed`) and what `example.remove` would take: its `models` with their records, the `records` that are no longer samples (`changed`) or that someone else `edited`, its images (`assets`), the fields that keep it from being removed (`blockedBy`), whether schema editing is `locked`, and whether the actor may remove it (`allowed`).',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $status = $this->removal->status();
        $counts = $context->actor->access->reachesAllContent();
        $media = $context->actor->can(Permission::ManageMedia);

        return [
            'installed' => $status['models'] !== [],
            'models' => $counts ? $status['models'] : array_map(static fn(array $model): array => [...$model, 'records' => 0], $status['models']),
            'records' => $counts ? $status['records'] : 0,
            'changed' => $counts ? $status['changed'] : 0,
            'edited' => $counts ? $status['edited'] : 0,
            'assets' => $media ? $status['assets'] : 0,
            'blockedBy' => $status['blockedBy'],
            'locked' => $this->editing === SchemaEditing::Locked,
            'allowed' => $counts && $media,
        ];
    }
}
