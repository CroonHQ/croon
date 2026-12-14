<?php

declare(strict_types=1);

namespace Croon\Http;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cross-site request forgery guard for requests a browser authenticates by
 * itself with the session cookie. Browsers send `Origin` (or `Sec-Fetch-Site`)
 * with every POST; a request from another site is refused. Clients that send
 * neither header are not browsers and cannot be forged this way.
 */
final class SameOrigin
{
    /**
     * @throws HttpError
     */
    public static function verify(Request $request): void
    {
        $origin = $request->headers->get('Origin');

        if ($origin !== null) {
            if ($origin !== $request->getSchemeAndHttpHost()) {
                throw new HttpError(Response::HTTP_FORBIDDEN, 'Cross-site requests are not allowed.');
            }

            return;
        }

        $site = $request->headers->get('Sec-Fetch-Site');

        if ($site !== null && ! in_array($site, ['same-origin', 'none'], true)) {
            throw new HttpError(Response::HTTP_FORBIDDEN, 'Cross-site requests are not allowed.');
        }
    }
}
