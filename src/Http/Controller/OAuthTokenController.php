<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\ActorType;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\Routes;
use Croon\OAuth\AgentConnections;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /api/oauth/token`: where a client exchanges the code a person's
 * consent gave it for tokens (`authorization_code`, with its PKCE
 * verifier), and later renews them (`refresh_token`). Clients are public:
 * what proves them is the verifier and the refresh token, which is
 * replaced at each use. Tokens are for this installation's MCP endpoint
 * and nothing else; a request that names another `resource` is refused.
 * Anyone may call it, so it knows only the clients a person was already
 * asked about and fetches nothing.
 */
final readonly class OAuthTokenController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        $field = static fn(string $name): string => is_string($request->request->get($name)) ? (string) $request->request->get($name) : '';
        $now = $this->container->clock->now();
        $resource = OAuthMetadataController::issuer($request) . Routes::MCP;

        if ($field('resource') !== '' && rtrim($field('resource'), '/') !== $resource) {
            return self::refuse('invalid_target', 'These tokens are for ' . $resource . ' only.');
        }

        $client = $field('client_id') === '' ? null : $this->container->oauthClients()->known($field('client_id'));

        if ($client === null) {
            return self::refuse('invalid_client', 'Unknown client_id.', Response::HTTP_UNAUTHORIZED);
        }

        $connections = $this->container->agentConnections();

        if ($field('grant_type') === 'authorization_code') {
            $grant = $this->container->authorizationCodes()->redeem($field('code'), $client, $field('redirect_uri'), $field('code_verifier'), $now);
            $issued = $grant === null ? null : $connections->create($client, $grant['userId'], $grant['role'], $grant['destructive'], $now);
        } elseif ($field('grant_type') === 'refresh_token') {
            $issued = $connections->refresh($field('refresh_token'), $client, $now);
        } else {
            return self::refuse('unsupported_grant_type', 'Use authorization_code or refresh_token.');
        }

        // Tokens for someone who can no longer act would only keep the client
        // trying, and their connection would stand for nothing.
        if ($issued !== null && $this->container->authenticator()->actor(ActorType::Token, $issued['connection']->id) === null) {
            $connections->revoke($issued['connection']->id);
            $issued = null;
        }

        if ($issued === null) {
            return self::refuse('invalid_grant', 'The code or refresh token is not valid, was used, or lapsed.');
        }

        return self::answer([
            'access_token' => $issued['accessToken'],
            'token_type' => 'Bearer',
            'expires_in' => AgentConnections::ACCESS_LIFETIME,
            'refresh_token' => $issued['refreshToken'],
        ], Response::HTTP_OK);
    }

    private static function refuse(string $error, string $description, int $status = Response::HTTP_BAD_REQUEST): JsonResponse
    {
        return self::answer(['error' => $error, 'error_description' => $description], $status);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function answer(array $body, int $status): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache', 'Access-Control-Allow-Origin' => '*']);
    }
}
