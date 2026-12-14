<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\LoginThrottle;
use Croon\Auth\SecretToken;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Croon\Http\SameOrigin;
use Croon\Http\SessionCookie;
use Croon\Operations\Outcome;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signs a person in to the panel with email and password and starts a
 * session. Only active people sign in, and every failure answers the same,
 * except that the right password of a person the `SignInLimit` suspends
 * answers 403 `suspended`, so they know to ask the administrator.
 * Repeated failures are throttled; successful sign-ins are logged and
 * remembered as the person's last sign-in.
 */
final readonly class LoginController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        SameOrigin::verify($request);
        $body = JsonBody::decode($request);
        $email = is_string($body['email'] ?? null) ? $body['email'] : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';

        $throttle = $this->container->loginThrottle();
        $key = LoginThrottle::key($email, $request->getClientIp() ?? '');
        $retryAfter = $throttle->retryAfter($key);

        if ($retryAfter > 0) {
            throw new HttpError(
                Response::HTTP_TOO_MANY_REQUESTS,
                'Too many failed sign-in attempts. Try again later.',
                ['retryAfter' => $retryAfter],
            );
        }

        $user = $this->container->users()->findByCredentials($email, $password);

        if ($user === null) {
            $throttle->recordFailure($key);

            throw new HttpError(Response::HTTP_UNAUTHORIZED, 'The email or the password is not correct.');
        }

        $throttle->clear($key);

        if ($this->container->signInLimit()->suspends($user)) {
            throw new HttpError(
                Response::HTTP_FORBIDDEN,
                'Only one person signs in to this installation. Ask its administrator.',
                ['reason' => 'suspended'],
            );
        }

        $now = $this->container->clock->now();
        $secret = $this->container->sessions()->start($user);
        $actor = $this->container->authenticator()->person($user, SecretToken::hash($secret));
        $this->container->users()->recordSignIn($user->id);
        $this->container->operationLog()->record('auth.sign_in', $actor, Outcome::Succeeded, [], 0, $now);

        $response = new JsonResponse($actor->toArray(), headers: ['Cache-Control' => 'no-store']);
        $response->headers->setCookie(SessionCookie::create($request, $secret, $now));

        return $response;
    }
}
