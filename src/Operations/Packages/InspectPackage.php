<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Packages\PackageImport;
use Croon\Packages\PackageStore;

/**
 * Starts inspecting a package (`file`) before importing it: `packages.run`
 * then verifies it and previews what importing it would change, batch by
 * batch, and the job waits, `checked`, for `packages.import`. An
 * inspection already waiting is replaced; an import writing refuses it
 * (`import_running`). Without the project permission, the preview marks
 * the project settings as not imported (`admins_only`).
 */
final readonly class InspectPackage extends PackageOperation
{
    public function __construct(
        private PackageStore $store,
        private PackageImport $import,
    ) {}

    public function name(): string
    {
        return 'packages.inspect';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts inspecting a package before importing it and returns the `job`: `packages.run` verifies it and previews what importing it would change, then the job waits for `packages.import`. It is refused while an import is writing (`import_running`).',
            Shape::object([
                'file' => Shape::string('File name of the package, as `packages.list` gives it.'),
            ]),
        );
    }

    public function parse(array $input): PackageFileInput
    {
        return self::file($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof PackageFileInput);
        self::package($this->store, $input->file, $context->actor);

        return ['job' => $this->import->start($input->file, $context->actor)->toArray()];
    }
}
