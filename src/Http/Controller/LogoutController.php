<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\Authenticator;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\SameOrigin;
use Croon\Http\SessionCookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ends the panel session on the server and removes its cookie.
 */
final readonly class LogoutController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        SameOrigin::verify($request);
        $secret = $request->cookies->get(Authenticator::SESSION_COOKIE);

        if (is_string($secret) && $secret !== '') {
            $this->container->sessions()->end($secret);
        }

        $response = new Response(status: Response::HTTP_NO_CONTENT);
        $response->headers->setCookie(SessionCookie::clear($request));

        return $response;
    }
}
