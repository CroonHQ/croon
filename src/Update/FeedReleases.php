<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Extension\Contract;

/**
 * What a release feed announces: its latest release, and the latest of
 * each major version, so an installation that stays on one (its Pro made
 * for that major's contract) keeps receiving its patch releases.
 */
final readonly class FeedReleases
{
    /**
     * @param  array<int, FeedRelease>  $majors  the latest release of each major version, by major
     */
    public function __construct(
        public FeedRelease $latest,
        public array $majors,
    ) {}

    /**
     * The release to offer an installation whose Pro was made for
     * `$contract`: the latest of that major version, or the latest of all
     * without Pro (null); null when the feed has none for that major.
     */
    public function offered(?int $contract): ?FeedRelease
    {
        return $contract === null ? $this->latest : $this->majors[$contract] ?? null;
    }

    /**
     * The latest release when it is of a newer major than the one offered
     * to `$contract`, which Pro keeps the installation from: null without
     * Pro or when the latest is the one offered.
     */
    public function heldBack(?int $contract): ?FeedRelease
    {
        return $contract !== null && Contract::of($this->latest->version) > $contract ? $this->latest : null;
    }
}
