<?php

declare(strict_types=1);

namespace Croon\Operations\Example;

use Croon\Auth\Permission;
use Croon\Example\ExampleRemoval;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Shape;
use Croon\Validation\ValidationFailed;

/**
 * Removes the example project an installation started with
 * (`ExampleRemoval`): the records of its models, the models, and its
 * images. It deletes content, structure, and files at once, so besides
 * the schema permission the actor must manage media and reach every
 * model and language, as nobody with less could delete all of it by
 * hand.
 */
final readonly class RemoveExample implements Destructive
{
    public function __construct(private ExampleRemoval $removal) {}

    public function name(): string
    {
        return 'example.remove';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Removes the example project this installation started with: every record of its models, whoever wrote it, then the models, its images nothing else uses, and its dashboard note. Up to 100 records per call: repeat it until `done` is true. Refused where schema editing is locked, while changes are pending, and while another model refers to its models (`in_use`).',
            Shape::object([
                'confirm' => Shape::string('Name of the project, typed out, required while records someone made theirs would be deleted (`changed` or `edited` in `example.get`).')->optional(),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof RemoveExampleInput);
        self::authorize($context);
        $status = $this->removal->status();
        $changed = $status['changed'] > 0 ? sprintf(', %d of them written or changed by someone since', $status['changed']) : '';
        $edited = $status['edited'] > 0 ? sprintf(', %d of them samples someone else edited', $status['edited']) : '';

        return sprintf(
            'remove the example project: %d %s (%s), their %d %s%s%s, and its images nothing else uses',
            count($status['models']),
            count($status['models']) === 1 ? 'model' : 'models',
            implode(', ', array_column($status['models'], 'label')),
            $status['records'],
            $status['records'] === 1 ? 'record' : 'records',
            $changed,
            $edited,
        );
    }

    public function parse(array $input): RemoveExampleInput
    {
        $errors = [];
        $confirm = $input['confirm'] ?? null;

        foreach (array_keys($input) as $key) {
            if ($key !== 'confirm') {
                $errors[(string) $key] = 'unknown';
            }
        }

        if ($confirm !== null && ! is_string($confirm)) {
            $errors['confirm'] = 'invalid';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new RemoveExampleInput(is_string($confirm) ? $confirm : null);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RemoveExampleInput);
        self::authorize($context);

        return $this->removal->remove($context->actor, $input->confirm);
    }

    /**
     * @throws OperationDenied `forbidden`
     */
    private static function authorize(OperationContext $context): void
    {
        if (! $context->actor->access->reachesAllContent() || ! $context->actor->can(Permission::ManageMedia)) {
            throw new OperationDenied('forbidden');
        }
    }
}
