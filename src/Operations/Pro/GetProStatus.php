<?php

declare(strict_types=1);

namespace Croon\Operations\Pro;

use Croon\Extension\ProStatus;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Update\ProCheck;
use Croon\Update\ProChecker;
use Croon\Update\ProInstaller;
use Croon\Update\ReleaseManifest;
use DateTimeImmutable;
use DateTimeZone;

/**
 * What Settings › Updates › Pro shows about installing Croon Pro, without
 * asking the license service: `installed`, the Pro there is (null without
 * one, or its `version`, whether it `loaded`, and why not); `check`, the last
 * check within a day for the release the key offers; `job`, the install that
 * has not ended; and `requirements`, the ids of what this server lacks to
 * install it (`zip`, `writable`, `storage`).
 */
final readonly class GetProStatus extends ProOperation
{
    public function __construct(
        private ProChecker $checker,
        private ProInstaller $installer,
        private JobRepository $jobs,
        private ProStatus $pro,
    ) {}

    public function name(): string
    {
        return 'pro.status';
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            'Shows the installed Croon Pro, the last check for the Pro release the license key offers, the running install job, and what this server lacks to install Pro, without asking the license service.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $job = $this->jobs->inStates(JobState::active(), kind: ProInstaller::KIND)[0] ?? null;

        return [
            'installed' => $this->pro->toArray(),
            'check' => $this->present($this->checker->last($context->now)),
            'job' => $job?->toArray(),
            'requirements' => $this->installer->failedRequirements(),
        ];
    }

    /**
     * The version of the Pro release the last check within a day found to
     * install, or null.
     */
    public function availableVersion(DateTimeImmutable $now): ?string
    {
        return $this->installable($this->checker->last($now))?->version;
    }

    /**
     * A check as the panel shows it: when it ran, why it failed, the
     * version the key offers, and that release when it can be installed
     * (newer than a loaded Pro, or any while Pro is absent or not loaded).
     *
     * @return array<string, mixed>|null
     */
    public function present(?ProCheck $check): ?array
    {
        if ($check === null) {
            return null;
        }

        return [
            'checkedAt' => $check->checkedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'error' => $check->error,
            'latest' => $check->manifest?->version,
            'available' => $this->installable($check)?->summary(),
        ];
    }

    private function installable(?ProCheck $check): ?ReleaseManifest
    {
        $manifest = $check?->manifest;
        $loaded = $this->pro->state === ProStatus::LOADED ? $this->pro->version : null;

        return $manifest !== null && ($loaded === null || $manifest->isNewerThan($loaded)) ? $manifest : null;
    }
}
