<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\LoginThrottle;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Croon\Http\SameOrigin;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /api/auth/password-reset` with `email` (and `locale`, the language
 * of the email): the sign-in screen's "Forgot your password?". It answers
 * 202 the same whether or not anyone has that email; an active person with
 * it is emailed a reset link after the response (`PasswordResets`).
 * Requests are limited by email and by client address, every request
 * counting, and answer 409 `mail_unavailable` while the installation does
 * not send email or has no panel address for links.
 */
final readonly class PasswordResetController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        SameOrigin::verify($request);
        $body = JsonBody::decode($request);
        $reader = new Input($body);
        $email = $reader->email('email');

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            throw new HttpError(Response::HTTP_UNPROCESSABLE_ENTITY, 'Some fields are invalid.', ['errors' => $exception->errors]);
        }

        $settings = $this->container->mailSettings()->get();

        if (! $settings->resetAvailable()) {
            throw new HttpError(
                Response::HTTP_CONFLICT,
                'This installation does not send password reset emails. Ask an administrator for a reset link.',
                ['reason' => 'mail_unavailable'],
            );
        }

        $throttle = $this->container->loginThrottle();
        $limits = [
            LoginThrottle::resetEmailKey($email) => LoginThrottle::MAXIMUM_RESETS_PER_EMAIL,
            LoginThrottle::resetAddressKey($request->getClientIp() ?? '') => LoginThrottle::MAXIMUM_RESETS_PER_ADDRESS,
        ];
        $retryAfter = max(array_map(
            static fn(string $key, int $maximum): int => $throttle->retryAfter($key, $maximum),
            array_keys($limits),
            $limits,
        ));

        if ($retryAfter > 0) {
            throw new HttpError(
                Response::HTTP_TOO_MANY_REQUESTS,
                'Too many password reset requests. Try again later.',
                ['retryAfter' => $retryAfter],
            );
        }

        foreach (array_keys($limits) as $key) {
            $throttle->recordFailure($key);
        }

        $locale = $body['locale'] ?? null;
        $this->container->passwordResets()->request(
            $email,
            is_string($locale) ? $locale : null,
            $settings,
            $this->container->settings()->get()->name,
        );

        return new JsonResponse((object) [], Response::HTTP_ACCEPTED, ['Cache-Control' => 'no-store']);
    }
}
