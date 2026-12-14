<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\Actor;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Croon\Http\ProblemResponse;
use Croon\Http\SameOrigin;
use Croon\Mcp\McpError;
use Croon\Mcp\McpReply;
use Croon\OAuth\AgentConnections;
use Croon\Support\JsonObjects;
use JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /api/mcp`: the MCP server for agents, over HTTP without state.
 * Each request holds one JSON-RPC message and is answered at once as
 * JSON, never as a stream, so it works where long connections are cut.
 * It takes a bearer token in the `Authorization` header, an API token or
 * the access token of an agent that signed in (OAuth), and never a
 * panel session: a browser
 * cannot be made to call it with a person's session, and a request a
 * browser sends from another site is refused.
 */
final readonly class McpController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        SameOrigin::verify($request);
        $actor = $this->actor($request);

        if ($actor === null) {
            // Where a client that signs agents in learns how (RFC 9728).
            $metadata = OAuthMetadataController::issuer($request) . '/.well-known/oauth-protected-resource';
            $response = ProblemResponse::create(Response::HTTP_UNAUTHORIZED, 'Send an API token, or sign in, in the Authorization header.');
            $response->headers->set('WWW-Authenticate', sprintf(
                'Bearer %sresource_metadata="%s"',
                $request->headers->has('Authorization') ? 'error="invalid_token", ' : '',
                $metadata,
            ));

            return $response;
        }

        try {
            $held = JsonObjects::decode($request->getContent(), JsonBody::MAXIMUM_DEPTH);
        } catch (JsonException) {
            return self::respond(McpReply::error(Response::HTTP_BAD_REQUEST, null, McpError::ParseError, 'The body is not valid JSON.'));
        }

        $message = JsonObjects::plain($held);

        if (! is_array($message) || array_is_list($message)) {
            return self::respond(McpReply::error(Response::HTTP_BAD_REQUEST, null, McpError::InvalidRequest, 'The body must be one JSON-RPC message.'));
        }

        // Only a tool's arguments may hold content values, which keep their objects.
        if (is_array($held) && is_array($held['params'] ?? null) && is_array($message['params'] ?? null) && is_array($held['params']['arguments'] ?? null)) {
            $message['params']['arguments'] = JsonObjects::members($held['params']['arguments']);
        }

        $server = $this->container->mcpServer($request->getSchemeAndHttpHost() . $request->getBasePath());

        return self::respond($server->handle($actor, $message, [
            'version' => $request->headers->get('MCP-Protocol-Version'),
            'method' => $request->headers->get('Mcp-Method'),
            'name' => $request->headers->get('Mcp-Name'),
        ]));
    }

    /**
     * Who the bearer token of the request stands for: an API token, or
     * an agent connected by signing in, whose access tokens work here
     * and nowhere else.
     */
    private function actor(Request $request): ?Actor
    {
        $authorization = $request->headers->get('Authorization');

        if ($authorization === null) {
            return null;
        }

        $authenticator = $this->container->authenticator();

        return preg_match('/^Bearer\s+(' . AgentConnections::ACCESS_PREFIX . '\S+)$/i', $authorization, $match) === 1
            ? $authenticator->connected($match[1], $this->container->clock->now())
            : $authenticator->authenticate($request);
    }

    private static function respond(McpReply $reply): Response
    {
        $headers = ['Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];

        if ($reply->body === null) {
            return new Response(status: $reply->status, headers: $headers);
        }

        // Results embed JSON as text: written plainly, it is shorter than
        // the escaped form a page would need.
        return (new JsonResponse($reply->body, $reply->status, $headers))
            ->setEncodingOptions(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
