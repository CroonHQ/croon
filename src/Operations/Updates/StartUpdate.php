<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Update\ReleaseInstaller;
use Croon\Update\UpdateChecker;
use Croon\Validation\Input;

/**
 * Starts installing the release the last check found, named by `version`
 * so a check made meanwhile cannot change what is installed
 * (`version_changed`): this major's release, or the newer major's that the
 * loaded Pro holds back, when the license key offers the Pro for it and
 * `acceptPro` says the person accepts that Pro stays unloaded until it is
 * installed. It is downloaded, verified, and staged by `updates.run`, then
 * waits for `updates.confirm`. Conflicts: `updates_by_deployment`, `no_update`, `not_newer`,
 * `pro_needs_update` (with the Pro version offered, `pro`),
 * `pro_unsupported` (with `why`), `requirements` (with the failed
 * `requirements`), `restore_running`, and `update_running`.
 */
final readonly class StartUpdate extends UpdateOperation
{
    public function __construct(
        private UpdateChecker $checker,
        private ReleaseInstaller $installer,
    ) {}

    public function name(): string
    {
        return 'updates.start';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts installing a release the last check found; `updates.run` then downloads, verifies, and stages it and `updates.confirm` lets it replace the code. Refuses with `updates_by_deployment`, `version_changed`, `no_update`, `not_newer`, `pro_needs_update` (send `acceptPro` if the person agrees), `pro_unsupported`, `requirements`, `restore_running`, or `update_running`.',
            Shape::object([
                'version' => Shape::string('Version to install, as the last check reports it.', maxLength: 60),
                'acceptPro' => Shape::boolean(UpdateOperation::ACCEPT_PRO)->optional(),
            ]),
        );
    }

    public function parse(array $input): StartUpdateInput
    {
        $reader = new Input($input);
        $version = $reader->text('version', 60);
        $acceptPro = $reader->bool('acceptPro');
        $reader->validate();

        return new StartUpdateInput($version, $acceptPro);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof StartUpdateInput);
        $this->installer->requireUpdatable();
        $check = $this->checker->last($context->now);
        $chosen = $check?->naming($input->version);
        $offered = $check->manifest ?? $check->next->manifest ?? null;

        if ($chosen === null && $offered !== null) {
            throw new OperationConflict('version_changed', ['version' => $offered->version]);
        }

        return ['job' => $this->installer->startFromCheck($chosen, $context->actor->id, $input->acceptPro)->toArray()];
    }
}
