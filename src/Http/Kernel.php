<?php

declare(strict_types=1);

namespace Croon\Http;

use LogicException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Throwable;

/**
 * Turns a request into a response: matches the route, runs its controller,
 * and converts every failure into an RFC 9457 problem response.
 *
 * Every response also carries the security headers that hold for all of
 * Croon, so they do not depend on the web server's configuration; a
 * controller that sends its own value keeps it. Strict-Transport-Security is
 * left to the host: it binds the whole domain to HTTPS for months, which
 * only whoever runs the domain can decide.
 */
final readonly class Kernel
{
    public const string CONTROLLER = '_controller';

    /**
     * Browsers never guess another type than the one sent, and other sites
     * see only this installation's origin, never its URLs.
     */
    private const array SECURITY_HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
    ];

    public function __construct(
        private RouteCollection $routes,
        private ControllerResolver $resolver,
        private LoggerInterface $logger,
        private ?HttpsRedirect $https = null,
    ) {}

    public function handle(Request $request): Response
    {
        try {
            $response = $this->https?->for($request) ?? $this->dispatch($request);
        } catch (Throwable $exception) {
            $response = $this->failure($exception);

            // Sites read from the browser why they got no content, also when no controller answered.
            if (Routes::servesSites($request->getPathInfo())) {
                $response->headers->add(ContentAccess::CORS);
            }
        }

        return self::secure($response)->prepare($request);
    }

    /**
     * Adds the security headers the response does not set itself; also used
     * for the maintenance answer, which never reaches the kernel.
     */
    public static function secure(Response $response): Response
    {
        foreach (self::SECURITY_HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    private function failure(Throwable $exception): ProblemResponse
    {
        if ($exception instanceof ResourceNotFoundException) {
            return ProblemResponse::create(Response::HTTP_NOT_FOUND);
        }

        if ($exception instanceof MethodNotAllowedException) {
            return ProblemResponse::create(Response::HTTP_METHOD_NOT_ALLOWED)
                ->setAllowedMethods($exception->getAllowedMethods());
        }

        if ($exception instanceof HttpError) {
            return ProblemResponse::create($exception->status, $exception->detail, $exception->extensions);
        }

        if ($exception instanceof RequestExceptionInterface) {
            return ProblemResponse::create(Response::HTTP_BAD_REQUEST);
        }

        $this->logger->error($exception->getMessage(), ['exception' => $exception]);

        return ProblemResponse::create(Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    private function dispatch(Request $request): Response
    {
        $matcher = new UrlMatcher($this->routes, (new RequestContext())->fromRequest($request));
        $attributes = $matcher->matchRequest($request);
        $controller = $attributes[self::CONTROLLER] ?? null;

        if (! is_string($controller) || ! is_subclass_of($controller, Controller::class)) {
            throw new LogicException(sprintf('Route "%s" has no valid controller.', $request->getPathInfo()));
        }

        foreach ($attributes as $name => $value) {
            if (is_string($name) && ! str_starts_with($name, '_')) {
                $request->attributes->set($name, $value);
            }
        }

        return $this->resolver->resolve($controller, $attributes)($request);
    }
}
