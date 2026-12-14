<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Schema\Schema;

/**
 * What a public endpoint may use besides what every package does
 * (`ExtensionServices`): the submissions of forms, a throttle, and
 * requests to the public internet. Part of the
 * extension contract (see https://croon.dev/docs/extensions).
 */
interface PublicServices extends ExtensionServices
{
    /**
     * The schema Croon runs on, as sites are served it; declared here too,
     * where public endpoints first had it, and the same as
     * `ExtensionServices::schema()`.
     */
    public function schema(): Schema;

    public function records(): PublicRecords;

    public function throttle(): PublicThrottle;

    /**
     * Requests to the public internet, guarded as webhooks are.
     */
    public function http(): PublicHttp;
}
