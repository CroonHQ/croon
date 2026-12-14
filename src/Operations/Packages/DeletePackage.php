<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Packages\PackageImport;
use Croon\Packages\PackageStore;

/**
 * Deletes a package (`file`) for good, refused while it is inspected or
 * imported (`in_use`).
 */
final readonly class DeletePackage extends PackageOperation implements Destructive
{
    public function __construct(
        private PackageStore $store,
        private JobRepository $jobs,
    ) {}

    public function name(): string
    {
        return 'packages.delete';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Deletes a package for good. It is refused while the package is inspected or imported (`in_use`).',
            Shape::object([
                'file' => Shape::string('File name of the package, as `packages.list` gives it.'),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof PackageFileInput);
        $package = self::package($this->store, $input->file, $context->actor);

        return sprintf('delete the package “%s” (from “%s”) for good', $package->file, $package->origin['name']);
    }

    public function parse(array $input): PackageFileInput
    {
        return self::file($input);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof PackageFileInput);

        self::package($this->store, $input->file, $context->actor);

        foreach ($this->jobs->inStates(JobState::active(), PackageImport::KIND, PackageImport::SUBJECT, lock: true) as $job) {
            if (($job->input['file'] ?? null) === $input->file) {
                throw new OperationConflict('in_use');
            }
        }

        $this->store->delete($input->file);

        return ['deleted' => $input->file];
    }
}
