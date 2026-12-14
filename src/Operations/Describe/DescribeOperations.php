<?php

declare(strict_types=1);

namespace Croon\Operations\Describe;

use Croon\Auth\Permission;
use Croon\Operations\Catalog;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Lists the operations the actor may run, each with its summary, the
 * permission it needs, whether it changes data, and its input as JSON
 * Schema, so an agent learns the admin API from the installation itself.
 * Operations the actor's role or a read-only token rules out are left
 * out; what an operation still refuses (a content scope, a locked schema)
 * is answered when it runs.
 */
final readonly class DescribeOperations implements Operation
{
    public function __construct(private Catalog $catalog) {}

    public function name(): string
    {
        return 'operations.describe';
    }

    public function permission(): ?Permission
    {
        return null;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists the operations you may run, with what each one does and the JSON Schema of its input.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        // The catalog it was given is the one it joins, so it adds itself.
        return ['operations' => array_map(self::present(...), $this->catalog->with($this)->runnableBy($context->actor))];
    }

    /**
     * @return array{name: string, summary: string, permission: string|null, changesData: bool, input: array<string, mixed>}
     */
    private static function present(Operation $operation): array
    {
        $description = $operation->describe();

        return [
            'name' => $operation->name(),
            'summary' => $description->summary,
            'permission' => $operation->permission()?->value,
            'changesData' => $operation->changesData(),
            'input' => $description->input->toArray(),
        ];
    }
}
