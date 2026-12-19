<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\LoginThrottle;
use Croon\Auth\SecretToken;
use Croon\Auth\WindowThrottle;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Croon\Http\SameOrigin;
use Croon\Http\SessionCookie;
use Croon\Operations\Outcome;
use Croon\Users\Recovery;
use Croon\Validation\ValidationFailed;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/api/auth/recover`, the sign-in screen's way back in through the file
 * `storage/recover` (`Recovery`). `GET` answers whether it is `open`;
 * `POST` with the file's `code` and a `password` gives the password to the
 * administrator, signs them in, and logs it as `auth.recover`. Without an
 * open file, `POST` answers 404; wrong codes from one address are
 * throttled (`MAXIMUM_WRONG_CODES` an hour).
 */
final readonly class RecoveryController implements Controller
{
    /** Wrong codes one address may send in an hour. */
    public const int MAXIMUM_WRONG_CODES = 10;

    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        $recovery = $this->container->recovery();

        if (! $request->isMethod('POST')) {
            return new JsonResponse(['open' => $recovery->open()], headers: ['Cache-Control' => 'no-store']);
        }

        SameOrigin::verify($request);
        $body = JsonBody::decode($request);
        $throttle = new WindowThrottle($this->container->connection(), $this->container->clock);
        $key = 'recovery:' . LoginThrottle::network($request->getClientIp() ?? '');
        $retryAfter = $throttle->retryAfter($key, self::MAXIMUM_WRONG_CODES, Recovery::LIFETIME);

        if ($retryAfter !== null) {
            throw new HttpError(Response::HTTP_TOO_MANY_REQUESTS, 'Too many wrong codes. Try again later.', ['retryAfter' => $retryAfter]);
        }

        try {
            $user = $recovery->recover($body['code'] ?? null, $body['password'] ?? null);
        } catch (ValidationFailed $exception) {
            if (isset($exception->errors['code'])) {
                $throttle->hit($key);
            }

            throw new HttpError(Response::HTTP_UNPROCESSABLE_ENTITY, 'Some fields are invalid.', ['errors' => $exception->errors]);
        }

        if ($user === null) {
            throw new HttpError(Response::HTTP_NOT_FOUND, 'Recovery is not open: create the file storage/recover on the server first.');
        }

        $now = $this->container->clock->now();
        $session = $this->container->sessions()->start($user);
        $actor = $this->container->authenticator()->person($user, SecretToken::hash($session));
        $this->container->users()->recordSignIn($user->id);
        $this->container->operationLog()->record('auth.recover', $actor, Outcome::Succeeded, [], 0, $now);

        $response = new JsonResponse($actor->toArray(), headers: ['Cache-Control' => 'no-store']);
        $response->headers->setCookie(SessionCookie::create($request, $session, $now));

        return $response;
    }
}
