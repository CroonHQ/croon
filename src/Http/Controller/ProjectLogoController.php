<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /api/project/logo/{file}`: one of the project's current logos or its
 * icon, public for the sign-in screen and the tab. Its random file name
 * changes with every upload, so it is cached for a year. Served as an
 * image only: the browser may not guess another type, and the response may
 * run nothing even if opened directly.
 */
final readonly class ProjectLogoController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        $file = $request->attributes->get('file');
        $project = $this->container->installed() ? $this->container->projectSettings() : null;
        $logo = $project !== null && is_string($file) ? $project->currentLogo($file) : null;

        if ($project === null || $logo === null) {
            throw new HttpError(Response::HTTP_NOT_FOUND);
        }

        $response = new BinaryFileResponse($project->logoPath($logo), headers: [
            'Content-Type' => $logo->mediaType(),
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
        $response->setContentDisposition('inline', 'image.' . pathinfo($logo->file, PATHINFO_EXTENSION));

        return $response;
    }
}
