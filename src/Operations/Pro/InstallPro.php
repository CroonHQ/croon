<?php

declare(strict_types=1);

namespace Croon\Operations\Pro;

use Croon\Extension\ProStatus;
use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Operations\Updates\StartUpdateInput;
use Croon\Update\ProChecker;
use Croon\Update\ProInstaller;
use Croon\Validation\Input;

/**
 * Starts installing the Croon Pro release the last check found, named by
 * `version` so a check made meanwhile cannot change what is installed
 * (`version_changed`). `pro.run` then downloads, verifies, and puts it in
 * place. Conflicts: `no_update`, `not_newer`, `requirements` (with the failed
 * `requirements`), `restore_running`, and `update_running` (a Croon update or
 * another install has not ended).
 */
final readonly class InstallPro extends ProOperation
{
    public function __construct(
        private ProChecker $checker,
        private ProInstaller $installer,
        private ProStatus $pro,
    ) {}

    public function name(): string
    {
        return 'pro.install';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts installing the Croon Pro release the last check found; `pro.run` then downloads, verifies, and installs it. Refuses with `version_changed`, `no_update`, `not_newer`, `requirements`, `restore_running`, or `update_running`.',
            Shape::object([
                'version' => Shape::string('Version to install, as the last check reports it.', maxLength: 60),
            ]),
        );
    }

    public function parse(array $input): StartUpdateInput
    {
        $reader = new Input($input);
        $version = $reader->text('version', 60);
        $reader->validate();

        return new StartUpdateInput($version);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof StartUpdateInput);
        $check = $this->checker->last($context->now);

        if ($check?->manifest !== null && $check->manifest->version !== $input->version) {
            throw new OperationConflict('version_changed', ['version' => $check->manifest->version]);
        }

        return ['job' => $this->installer->start($check, $this->pro->state === ProStatus::LOADED, $context->actor->id)->toArray()];
    }
}
