<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\Authenticator;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Croon\Http\OperationProblem;
use Croon\Http\SameOrigin;
use Croon\Http\SessionCookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The admin API: `POST /api/admin/{operation}` runs one operation of the
 * engine for the authenticated actor and maps its outcome to HTTP.
 */
final readonly class AdminOperationController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        if (Authenticator::usesSessionCookie($request)) {
            SameOrigin::verify($request);
        }

        $actor = $this->container->authenticator()->authenticate($request);

        if ($actor === null) {
            throw new HttpError(Response::HTTP_UNAUTHORIZED, 'Sign in or send an API token.');
        }

        $operation = $request->attributes->get('operation');
        $body = $request->getContent() === '' ? [] : JsonBody::decodeHoldingObjects($request);

        try {
            $result = $this->container->engine($request->getSchemeAndHttpHost() . $request->getBasePath())->run($actor, is_string($operation) ? $operation : '', $body);
        } catch (Throwable $exception) {
            throw OperationProblem::from($exception) ?? $exception;
        }

        $response = new JsonResponse($result, headers: ['Cache-Control' => 'no-store']);

        // Sessions expire after a period without use: renew the cookie with it.
        $secret = $request->cookies->get(Authenticator::SESSION_COOKIE);

        if (Authenticator::usesSessionCookie($request) && is_string($secret)) {
            $response->headers->setCookie(SessionCookie::create($request, $secret, $this->container->clock->now()));
        }

        return $response;
    }
}
