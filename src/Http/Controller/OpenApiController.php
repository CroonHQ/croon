<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\Authenticator;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\SameOrigin;
use Croon\Operations\Describe\OpenApiDocument;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /api/admin/openapi.json`: the admin API of this installation as an
 * OpenAPI document, for anyone signed in or holding an API token. It lists
 * every operation, whatever the actor may run: it holds nothing the
 * documentation does not, and tools that read it expect the whole API.
 */
final readonly class OpenApiController implements Controller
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

        if ($this->container->authenticator()->authenticate($request) === null) {
            throw new HttpError(Response::HTTP_UNAUTHORIZED, 'Sign in or send an API token.');
        }

        $baseUrl = $request->getSchemeAndHttpHost() . $request->getBasePath();
        $document = new OpenApiDocument($this->container->catalog($baseUrl));

        return (new JsonResponse($document->toArray($baseUrl), headers: ['Cache-Control' => 'private, no-store']))
            ->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
}
