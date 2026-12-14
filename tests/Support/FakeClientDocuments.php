<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Closure;
use Croon\OAuth\ClientDocuments;

/**
 * Answers client metadata documents from memory and counts the fetches;
 * `$onFetch` runs at each one, for a test that looks at when they happen.
 */
final class FakeClientDocuments implements ClientDocuments
{
    public int $fetches = 0;

    /**
     * @param  array<string, string>  $documents  bodies by URL
     * @param  (Closure(): void)|null  $onFetch
     */
    public function __construct(public array $documents = [], private readonly ?Closure $onFetch = null) {}

    public function fetch(string $url, string $address): ?string
    {
        $this->fetches++;
        ($this->onFetch)?->__invoke();

        return $this->documents[$url] ?? null;
    }
}
