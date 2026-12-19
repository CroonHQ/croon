<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Auth\LoginThrottle;

/**
 * A request to a public endpoint as the core read it: what the endpoint
 * needs, never the framework's request, so a package never depends on
 * it. A JSON body is in `json`; a form or multipart body is in `fields`,
 * with its files in `files`. Part of the extension contract (see
 * https://croon.dev/docs/extensions).
 */
final readonly class PublicRequest
{
    /**
     * @param  string  $method  `GET`, `HEAD`, or `POST`
     * @param  string  $path  what follows `/api/{name}/`, '' for the endpoint itself (`contact`, `files/abc`)
     * @param  array<mixed>  $query  the query string, decoded
     * @param  array<mixed>|null  $json  a JSON body that is an object or a list; null without one
     * @param  array<mixed>  $fields  the fields of a form or multipart body
     * @param  list<PublicUpload>  $files  the files of a multipart body
     * @param  string  $clientIp  the address the request came from, as the server sees it
     * @param  array<string, string>  $headers  by lowercase name
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public ?array $json = null,
        public array $fields = [],
        public array $files = [],
        public string $clientIp = '',
        private array $headers = [],
    ) {}

    /**
     * What to count the sender's requests under: `clientIp`, or the /64
     * network of an IPv6 address, which is what one connection is given.
     */
    public function clientNetwork(): string
    {
        return LoginThrottle::network($this->clientIp);
    }

    /**
     * A request header, by any letter case, or null when it was not sent.
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
