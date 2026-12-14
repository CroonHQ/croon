<?php

declare(strict_types=1);

namespace Croon\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An HTTP endpoint. Route attributes are available in `$request->attributes`.
 */
interface Controller
{
    public function __invoke(Request $request): Response;
}
