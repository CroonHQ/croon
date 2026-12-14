<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\Routes;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The two documents an OAuth client reads before asking anyone anything:
 * what protects the MCP endpoint (`/.well-known/oauth-protected-resource`,
 * RFC 9728), and how this installation, which is its own authorization
 * server, signs agents in (`/.well-known/oauth-authorization-server` and
 * `/.well-known/openid-configuration`, RFC 8414). Both are public and say
 * nothing of the project; their addresses follow the one the request
 * came to, so they are right behind any domain and in a subfolder, and
 * are never kept by a shared cache, which serves every domain alike.
 */
final readonly class OAuthMetadataController implements Controller
{
    public const string RESOURCE = 'resource';

    public const string SERVER = 'server';

    /** Route attribute naming which of the two documents a route serves. */
    public const string DOCUMENT = 'document';

    public function __construct(private bool $installed) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->installed) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        $issuer = self::issuer($request);
        $document = $request->attributes->get(self::DOCUMENT) === self::RESOURCE
            ? [
                'resource' => $issuer . Routes::MCP,
                'authorization_servers' => [$issuer],
                'bearer_methods_supported' => ['header'],
                'resource_name' => 'Croon',
            ]
            : [
                'issuer' => $issuer,
                'authorization_endpoint' => $issuer . Routes::AUTHORIZE,
                'token_endpoint' => $issuer . Routes::OAUTH_TOKEN,
                'registration_endpoint' => $issuer . Routes::OAUTH_REGISTER,
                'response_types_supported' => ['code'],
                'grant_types_supported' => ['authorization_code', 'refresh_token'],
                'code_challenge_methods_supported' => ['S256'],
                'token_endpoint_auth_methods_supported' => ['none'],
                'client_id_metadata_document_supported' => true,
                'authorization_response_iss_parameter_supported' => true,
            ];

        return (new JsonResponse($document, headers: ['Cache-Control' => 'private, max-age=3600', 'Access-Control-Allow-Origin' => '*']))
            ->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Where this installation is served, which names it as the issuer of
     * its tokens.
     */
    public static function issuer(Request $request): string
    {
        return $request->getSchemeAndHttpHost() . $request->getBasePath();
    }
}
