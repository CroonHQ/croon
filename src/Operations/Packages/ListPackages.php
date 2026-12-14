<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Backups\BackupBuilder;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Packages\Package;
use Croon\Packages\PackageBuilder;
use Croon\Packages\PackageImport;
use Croon\Packages\PackageStore;
use Croon\Packages\PasswordBox;
use Croon\Project\ProjectSettingsEditor;
use Croon\Update\ReleaseFeed;

/**
 * Packages, newest first, exported here or uploaded; `export` and
 * `import`, the export and the import (or inspection) that have not ended
 * (null when none), so the panel resumes one left running; `keep`, how
 * many exported packages are kept (as many as backups; uploaded ones stay
 * until deleted); `freeBytes`, the free space
 * on their disk, or null where the host does not tell; `encryption`,
 * whether this server can seal people and secrets (libsodium); and
 * `installer`, where the single-file installer of this installation's
 * release feed is downloaded, to install a new server from a package
 * that carries Croon (null when the feed is not a web address).
 *
 * Only packages of the types the actor handles are listed, and only their
 * jobs: someone else's job of another type reads as none, and starting
 * one meanwhile is refused as it is while any runs (`backup_running`,
 * `import_running`), without saying whose.
 */
final readonly class ListPackages extends PackageOperation
{
    public function __construct(
        private PackageStore $store,
        private JobRepository $jobs,
        private ProjectSettingsEditor $settings,
        private string $feedUrl,
    ) {}

    public function name(): string
    {
        return 'packages.list';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Lists packages, newest first, exported here or uploaded, with the unfinished `export` and `import` jobs (null when none), how many exports are kept (`keep`), the `freeBytes` of disk left, whether this server can seal people and secrets (`encryption`), and where to download the installer for packages that carry Croon (`installer`).',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $access = $context->actor->access;
        $handled = fn(?Job $job): ?Job => $job !== null && $this->store->typeOf($job)->handledBy($access) ? $job : null;
        $export = $handled($this->jobs->inStates(JobState::active(), PackageBuilder::KIND, BackupBuilder::SUBJECT)[0] ?? null);
        $import = $handled($this->jobs->inStates(JobState::active(), PackageImport::KIND, PackageImport::SUBJECT)[0] ?? null);
        $packages = array_filter($this->store->all(), static fn(Package $package): bool => $package->packageType()->handledBy($access));

        return [
            'packages' => array_values(array_map(static fn(Package $package): array => $package->toArray(), $packages)),
            'export' => $export?->toArray(),
            'import' => $import?->toArray(),
            'keep' => $this->settings->get()->keepBackups,
            'freeBytes' => $this->store->freeBytes(),
            'encryption' => PasswordBox::available(),
            'installer' => ReleaseFeed::installerUrl($this->feedUrl),
        ];
    }
}
