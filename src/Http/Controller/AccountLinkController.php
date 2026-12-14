<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\SecretToken;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Croon\Http\SameOrigin;
use Croon\Http\SessionCookie;
use Croon\Operations\Outcome;
use Croon\Users\LinkPurpose;
use Croon\Validation\ValidationFailed;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One-time account links, for people who are not signed in.
 * `GET /api/auth/links/{secret}` tells the invitation and password pages
 * what the link is for and whose it is; `POST` with `password` (and, for
 * an invitation, `name`) uses it, signs the person in, and logs it as
 * `auth.accept_invitation` or `auth.reset_password`. A link that is
 * unknown, used, or expired answers 404, whatever the reason. A link of a
 * person the `SignInLimit` would not let in answers 403 `suspended`, and
 * stays unused, so it still works if Pro allows a team again.
 */
final readonly class AccountLinkController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        $secret = $request->attributes->getString('secret');
        $links = $this->container->accountLinks();

        if ($request->isMethod('POST')) {
            SameOrigin::verify($request);
        }

        [$link, $user] = $links->find($secret) ?? throw self::notFound();

        if (! $this->container->signInLimit()->admits($user)) {
            throw new HttpError(
                Response::HTTP_FORBIDDEN,
                'Only one person signs in to this installation. Ask its administrator.',
                ['reason' => 'suspended'],
            );
        }

        if (! $request->isMethod('POST')) {

            return new JsonResponse(
                ['purpose' => $link->purpose->value, 'email' => $user->email, 'name' => $user->name, 'expiresAt' => $link->expiresAt],
                headers: ['Cache-Control' => 'no-store'],
            );
        }

        $body = JsonBody::decode($request);
        $connection = $this->container->connection();
        $purpose = $link->purpose;

        try {
            // A link used by another request meanwhile rolls everything back.
            $user = $connection->transaction(
                static fn() => $links->accept($secret, $body['name'] ?? null, $body['password'] ?? null) ?? throw self::notFound(),
            );
        } catch (ValidationFailed $exception) {
            throw new HttpError(Response::HTTP_UNPROCESSABLE_ENTITY, 'Some fields are invalid.', ['errors' => $exception->errors]);
        }

        $now = $this->container->clock->now();
        $session = $this->container->sessions()->start($user);
        $actor = $this->container->authenticator()->person($user, SecretToken::hash($session));
        $this->container->users()->recordSignIn($user->id);
        $this->container->operationLog()->record(
            $purpose === LinkPurpose::Invitation ? 'auth.accept_invitation' : 'auth.reset_password',
            $actor,
            Outcome::Succeeded,
            [],
            0,
            $now,
        );

        $response = new JsonResponse($actor->toArray(), headers: ['Cache-Control' => 'no-store']);
        $response->headers->setCookie(SessionCookie::create($request, $session, $now));

        return $response;
    }

    private static function notFound(): HttpError
    {
        return new HttpError(Response::HTTP_NOT_FOUND, 'This link does not work: it was used, it expired, or it was replaced by a newer one.');
    }
}
