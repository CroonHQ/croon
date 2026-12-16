<?php

declare(strict_types=1);

namespace Croon\Config;

use Croon\License\LicenseService;
use Croon\Update\ReleaseFeed;

/**
 * Where an installation looks for releases (`updates.feed` in config.php),
 * which release keys it trusts besides the ones in the code
 * (`updates.keys`, base64), and which license service activates its Pro
 * key (`updates.licenses`), for a private release channel or a test
 * server, and whether the panel may install updates at all
 * (`updates.mode`, `builtin` or `deployment`). They live in config.php, never in the database, so only someone
 * who can already replace the code by FTP can change them.
 */
final readonly class UpdateConfig
{
    /**
     * @param  list<string>  $keys
     */
    public function __construct(
        public string $feed = ReleaseFeed::DEFAULT_URL,
        public array $keys = [],
        public string $licenses = LicenseService::DEFAULT_URL,
        public UpdateMode $mode = UpdateMode::Builtin,
    ) {}
}
