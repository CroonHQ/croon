<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * An address of a package that sites call without signing in, such as
 * Pro's forms, registered with `Registry::addPublicEndpoint()` and served
 * at `/api/{name}` and below. The core routes the request, answers CORS
 * preflights, caps and parses the body, cleans up uploaded files after the
 * request, and turns what the endpoint throws into a 500 without details;
 * the endpoint decides everything else, as nothing checks who calls it.
 * Part of the extension contract (see https://croon.dev/docs/extensions).
 */
interface PublicEndpoint
{
    /**
     * Answers a GET, HEAD, or POST: `$request->path` is what follows
     * `/api/{name}/`.
     */
    public function handle(PublicRequest $request, PublicServices $services): PublicAnswer;
}
