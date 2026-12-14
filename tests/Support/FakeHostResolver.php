<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Webhooks\HostResolver;

/**
 * Resolves host names from a table a test sets, never through DNS.
 */
final class FakeHostResolver implements HostResolver
{
    /**
     * @param  array<string, list<string>>  $hosts
     */
    public function __construct(public array $hosts = ['hooks.example.com' => ['93.184.215.14'], 'localhost' => ['127.0.0.1']]) {}

    /** How many lookups were made. */
    public int $lookups = 0;

    public function resolve(string $host): array
    {
        $this->lookups++;

        return $this->hosts[$host] ?? [];
    }
}
