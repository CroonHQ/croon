<?php

declare(strict_types=1);

namespace Croon\Http;

use Croon\Auth\Actor;
use Croon\Container;
use Croon\Content\ContentToken;
use Croon\Previews\PreviewCredentials;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the Content API and the sync API share: their CORS headers (any
 * origin, since they never depend on cookies) and how a request's content
 * token, or the Content API's preview credential, is read.
 */
final class ContentAccess
{
    public const array CORS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, HEAD, OPTIONS',
        'Access-Control-Allow-Headers' => 'Authorization',
        'Access-Control-Max-Age' => '86400',
    ];

    /**
     * The content token the request sends (`Authorization: Bearer crt_…`),
     * or null when it sends none.
     *
     * @throws HttpError 401 for a token that is not valid, or whose creator is not active
     */
    public static function token(Request $request, Container $container): ?ContentToken
    {
        if (! $request->headers->has('Authorization')) {
            return null;
        }

        $token = $container->contentTokens()->resolve(self::bearer($request) ?? '');

        // A token stops working while the person who created it is not active.
        if ($token === null || $container->users()->find($token->createdBy)?->isActive() !== true) {
            throw new HttpError(Response::HTTP_UNAUTHORIZED, 'The content token is not valid.');
        }

        return $token;
    }

    /**
     * The actor of the preview credential the request sends
     * (`Authorization: Bearer crp_…`), with their current access, or null
     * when it sends none (a content token, or no credential).
     *
     * @throws HttpError 401 for a credential that is not valid, has expired, or whose actor can no longer act
     */
    public static function previewer(Request $request, Container $container): ?Actor
    {
        $secret = self::bearer($request);

        if ($secret === null || ! str_starts_with($secret, PreviewCredentials::PREFIX)) {
            return null;
        }

        return $container->previewCredentials()->resolve($secret)
            ?? throw new HttpError(Response::HTTP_UNAUTHORIZED, 'The preview credential is not valid or has expired.');
    }

    /**
     * A problem response with the CORS headers, so browsers can read it.
     */
    public static function problem(HttpError $error): Response
    {
        $response = ProblemResponse::create($error->status, $error->detail, $error->extensions);
        $response->headers->add(self::CORS);

        return $response;
    }

    /** The credential of an `Authorization: Bearer …` header, or null without one. */
    private static function bearer(Request $request): ?string
    {
        return preg_match('/^Bearer\s+(\S+)$/i', $request->headers->get('Authorization') ?? '', $match) === 1 ? $match[1] : null;
    }
}
