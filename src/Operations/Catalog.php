<?php

declare(strict_types=1);

namespace Croon\Operations;

use Croon\Auth\Actor;
use Croon\Auth\ActorType;
use LogicException;

/**
 * Every operation of the admin API, by name.
 */
final readonly class Catalog
{
    /** @var array<string, Operation> */
    private array $operations;

    /**
     * @param  list<Operation>  $operations
     */
    public function __construct(array $operations)
    {
        $byName = [];

        foreach ($operations as $operation) {
            if (isset($byName[$operation->name()])) {
                throw new LogicException(sprintf('Operation "%s" is registered twice.', $operation->name()));
            }

            $byName[$operation->name()] = $operation;
        }

        $this->operations = $byName;
    }

    /**
     * The catalog with one more operation, for an operation that reads
     * the catalog it belongs to.
     */
    public function with(Operation $operation): self
    {
        return new self([...array_values($this->operations), $operation]);
    }

    /**
     * @return list<Operation>
     */
    public function all(): array
    {
        return array_values($this->operations);
    }

    /**
     * The operations `$actor` may run, by name: those whose permission
     * their role has, without the ones that change data for a read-only
     * token and the ones only people run for anything else. What an
     * operation still refuses (a content scope, a locked
     * schema) is answered when it runs.
     *
     * @return list<Operation>
     */
    public function runnableBy(Actor $actor): array
    {
        $operations = array_values(array_filter(
            $this->operations,
            static function (Operation $operation) use ($actor): bool {
                $permission = $operation->permission();

                return ($permission === null || $actor->can($permission))
                    && ! ($operation->changesData() && $actor->readOnly)
                    && ! ($operation instanceof ForPeople && $actor->type !== ActorType::User);
            },
        ));
        usort($operations, static fn(Operation $a, Operation $b): int => $a->name() <=> $b->name());

        return $operations;
    }

    /**
     * @return Operation
     *
     * @throws UnknownOperation
     */
    public function get(string $name): Operation
    {
        return $this->operations[$name] ?? throw new UnknownOperation(sprintf('Unknown operation "%s".', $name));
    }
}
