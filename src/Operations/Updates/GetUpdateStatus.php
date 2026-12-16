<?php

declare(strict_types=1);

namespace Croon\Operations\Updates;

use Croon\Config\UpdateMode;
use Croon\Extension\ProStatus;
use Croon\Install\Requirement;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Pro\GetProStatus;
use Croon\Operations\Shape;
use Croon\Update\Maintenance;
use Croon\Update\NativeHttpClient;
use Croon\Update\ReleaseInstaller;
use Croon\Update\ReleaseManifest;
use Croon\Update\UpdateCheck;
use Croon\Update\UpdateChecker;
use Croon\Update\UpdateRequirements;
use Croon\Update\UpdateStore;
use DateTimeZone;

/**
 * What Settings › Updates shows, without asking the release feed:
 * `version`, the installed version; `requirements`, whether this server
 * can update at all; `trusted`, whether it trusts a release key; `check`,
 * the last check for updates within a day (with the newer release it
 * found, its notes, and whether this server can run it, and the newer
 * major the loaded Pro holds back, with the Pro the license offers for
 * it), or null;
 * `job`, the update that has not ended; `rollback`, the versions of the
 * last update, while its copies are kept; `maintenance`, why
 * maintenance mode is on (`update`, `rollback_failed`, or a
 * restore's `restoring` and `restore`), or null;
 * `mode`, `builtin` or `deployment` (config.php `updates.mode`): with
 * `deployment` the panel announces newer releases but cannot install them
 * (`updates.start` and `updates.upload` refuse with `updates_by_deployment`);
 * `repository`, whether the installation folder is a Git repository, whose
 * files an update changes and that are then committed and deployed;
 * `pro`, null without the Pro package, or whether it loaded, its version,
 * and why it did not (`ProRefused`); and `proUpdate`, the version of the
 * Pro release the last check found to install, or null.
 */
final readonly class GetUpdateStatus extends UpdateOperation
{
    /**
     * @param  list<non-empty-string>  $keys
     */
    public function __construct(
        private string $version,
        private string $feedUrl,
        private array $keys,
        private UpdateChecker $checker,
        private UpdateRequirements $requirements,
        private UpdateStore $store,
        private JobRepository $jobs,
        private Maintenance $maintenance,
        private ProStatus $pro,
        private GetProStatus $proStatus,
        private UpdateMode $mode = UpdateMode::Builtin,
        private bool $repository = false,
    ) {}

    public function name(): string
    {
        return 'updates.status';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Shows the installed version, whether this server can update (`mode`: `builtin` or `deployment`), whether it is a Git repository (`repository`), the last check for updates, the running update job, maintenance mode, and the version of the Croon Pro release to install (`proUpdate`), without asking the release feed.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $job = $this->jobs->inStates(JobState::active(), kind: ReleaseInstaller::KIND)[0] ?? null;
        $rollback = $this->store->readJson('rollback/rollback.json');

        return [
            'version' => $this->version,
            'php' => PHP_VERSION,
            'feed' => $this->feedUrl,
            'mode' => $this->mode->value,
            'repository' => $this->repository,
            'trusted' => $this->keys !== [],
            'outbound' => NativeHttpClient::available(),
            'requirements' => self::requirements($this->requirements->forUpdating()),
            'check' => $this->present($this->checker->last($context->now)),
            'job' => $job?->toArray(),
            'rollback' => is_array($rollback) && ($rollback['state'] ?? null) === 'swapped'
                ? ['from' => $rollback['from'] ?? null, 'to' => $rollback['to'] ?? null]
                : null,
            'maintenance' => $this->maintenance->reason($context->now),
            'pro' => $this->pro->toArray(),
            'proUpdate' => $this->proStatus->availableVersion($context->now),
        ];
    }

    /**
     * A check as the panel shows it: when it ran, the latest version, the
     * release when it is newer than this one, and the newer major held back.
     *
     * @return array<string, mixed>|null
     */
    public function present(?UpdateCheck $check): ?array
    {
        if ($check === null) {
            return null;
        }

        $next = $check->next;
        $held = $next === null ? null : $this->release($next->manifest);

        return [
            'checkedAt' => $check->checkedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'error' => $check->error,
            'latest' => $check->manifest?->version,
            'heldBack' => $check->heldBack,
            'available' => $this->release($check->manifest),
            'next' => $held === null ? null : [...$held, 'pro' => $next->pro?->toArray()],
        ];
    }

    /**
     * A release newer than this Croon with what it needs here, or null.
     *
     * @return array<string, mixed>|null
     */
    private function release(?ReleaseManifest $manifest): ?array
    {
        return $manifest !== null && $manifest->isNewerThan($this->version)
            ? [...$manifest->summary(), 'requirements' => self::requirements($this->requirements->forRelease($manifest))]
            : null;
    }

    /**
     * @param  list<Requirement>  $requirements
     * @return list<array{id: string, passed: bool, required: bool, value: string}>
     */
    private static function requirements(array $requirements): array
    {
        return array_map(static fn(Requirement $requirement): array => $requirement->toArray(), $requirements);
    }
}
