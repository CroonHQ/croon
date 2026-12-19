<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\LoginThrottle;
use Croon\Auth\WindowThrottle;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\OAuth\OAuthClients;
use JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /api/oauth/register`: dynamic client registration (RFC 7591),
 * for agents that cannot name a metadata document as their ID. Anyone
 * may register, as the protocol means it: a client gets an ID and
 * nothing else, no secret and no access, and still needs a person to
 * sign in and agree. Only public clients are registered, with the
 * addresses they may be sent back to, and only so many from one address
 * in an hour, since each one is written to the database.
 */
final readonly class OAuthRegisterController implements Controller
{
    /** How many clients one address registers in `WINDOW` seconds. */
    public const int MAXIMUM_REGISTRATIONS = 20;

    /** The hour registrations are counted in, in seconds. */
    public const int WINDOW = 3600;

    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        try {
            $metadata = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $metadata = null;
        }

        if (! is_array($metadata) || OAuthClients::errors($metadata) !== []) {
            $invalid = is_array($metadata) && isset(OAuthClients::errors($metadata)['redirect_uris']) ? 'invalid_redirect_uri' : 'invalid_client_metadata';

            return self::answer(['error' => $invalid, 'error_description' => 'A client needs a client_name of one line and up to ten redirect_uris, HTTPS or on this machine.'], Response::HTTP_BAD_REQUEST);
        }

        $wait = (new WindowThrottle($this->container->connection(), $this->container->clock))
            ->attempt('oauth.register:' . LoginThrottle::network($request->getClientIp() ?? ''), self::MAXIMUM_REGISTRATIONS, self::WINDOW);

        if ($wait !== null) {
            $refused = self::answer(['error' => 'too_many_requests', 'error_description' => 'Too many clients registered from this address. Try again later.'], Response::HTTP_TOO_MANY_REQUESTS);
            $refused->headers->set('Retry-After', (string) $wait);

            return $refused;
        }

        $client = $this->container->oauthClients()->register(
            is_string($metadata['client_name'] ?? null) ? $metadata['client_name'] : '',
            array_values(array_filter((array) ($metadata['redirect_uris'] ?? []), is_string(...))),
            $this->container->clock->now(),
        );

        return self::answer([
            'client_id' => $client->clientId,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirectUris,
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
        ], Response::HTTP_CREATED);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function answer(array $body, int $status): JsonResponse
    {
        return (new JsonResponse($body, $status, ['Cache-Control' => 'no-store']))
            ->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_UNESCAPED_SLASHES);
    }
}
