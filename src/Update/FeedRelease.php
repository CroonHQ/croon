<?php

declare(strict_types=1);

namespace Croon\Update;

/**
 * The latest release a feed announces: its version and where its signed
 * manifest and archive are.
 */
final readonly class FeedRelease
{
    public function __construct(
        public string $version,
        public string $manifestUrl,
        public string $archiveUrl,
    ) {}
}
