<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /api/project`: what the sign-in screen shows before anyone signs in,
 * the project's name, logo, and accent colour, and whether people can ask
 * for a password reset email (`passwordReset`). Nothing else of the
 * settings is public.
 */
final readonly class ProjectController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        return new JsonResponse(
            $this->container->projectSettings()->get()->toPublicArray() + ['passwordReset' => $this->container->mailSettings()->get()->resetAvailable()],
            headers: ['Cache-Control' => 'no-cache'],
        );
    }
}
