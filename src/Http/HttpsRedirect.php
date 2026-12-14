<?php

declare(strict_types=1);

namespace Croon\Http;

use Croon\Container;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends plain HTTP requests to the same address over HTTPS when
 * `https_redirect` is on in config.php, for hosts whose panel cannot and
 * whose only other way is the `.htaccess` that updates replace. The
 * redirect is temporary (307), so browsers do not remember it once the
 * setting is off, and keeps the method and body.
 */
final readonly class HttpsRedirect
{
    public function __construct(private Container $container) {}

    public function for(Request $request): ?RedirectResponse
    {
        if ($request->isSecure() || self::forwardedFromHttps($request)) {
            return null;
        }

        $servesSites = Routes::servesSites($request->getPathInfo());

        // Browsers refuse a redirected preflight, and would never get to the request it asks about.
        if ($servesSites && $request->isMethod('OPTIONS')) {
            return null;
        }

        if (! $this->container->installed() || ! $this->container->config()->httpsRedirect) {
            return null;
        }

        // The port is left out: HTTPS never answers on the one HTTP came in by.
        $response = new RedirectResponse('https://' . $request->getHost() . $request->getRequestUri(), Response::HTTP_TEMPORARY_REDIRECT);

        // A site that reads content from the browser must be able to follow it.
        if ($servesSites) {
            $response->headers->add(ContentAccess::CORS);
        }

        return $response;
    }

    /**
     * Whether a proxy says the visitor already came by HTTPS: redirecting
     * them again would never end. Anyone can send the header, and all it
     * gets them is no redirect.
     */
    private static function forwardedFromHttps(Request $request): bool
    {
        return str_contains(strtolower($request->headers->get('X-Forwarded-Proto') ?? ''), 'https');
    }
}
