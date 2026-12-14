<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\ActorType;
use Croon\Auth\Authenticator;
use Croon\Auth\Permission;
use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\SameOrigin;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /api/admin/packages/{file}`: downloads an export package, streamed
 * from `storage/packages/` as an attachment, with ranges so a broken
 * download resumes. Only people signed in to the panel with the schema
 * permission may download, never API tokens (`sessions_only`), and only
 * the types they handle, as the package operations check them: a complete
 * package answers as missing to those without the project permission.
 * Each download is logged once.
 */
final readonly class PackageDownloadController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        if ($request->headers->has('Authorization')) {
            throw new HttpError(Response::HTTP_FORBIDDEN, 'Packages are downloaded from the panel only.', ['reason' => 'sessions_only']);
        }

        if (! Authenticator::usesSessionCookie($request)) {
            throw new HttpError(Response::HTTP_UNAUTHORIZED, 'Sign in to download packages.');
        }

        SameOrigin::verify($request);
        $actor = $this->container->authenticator()->authenticate($request)
            ?? throw new HttpError(Response::HTTP_UNAUTHORIZED, 'Sign in to download packages.');

        if ($actor->type !== ActorType::User || ! $actor->can(Permission::ManageSchema)) {
            throw new HttpError(Response::HTTP_FORBIDDEN, 'You may not download packages.', ['reason' => 'forbidden']);
        }

        $file = $request->attributes->get('file');
        $package = is_string($file) ? $this->container->packageStore()->find($file) : null;

        if (! is_string($file) || $package === null || ! $package->packageType()->visibleTo($actor->access)) {
            throw new HttpError(Response::HTTP_NOT_FOUND, 'This package does not exist.');
        }

        if (! $package->packageType()->handledBy($actor->access)) {
            throw new HttpError(Response::HTTP_FORBIDDEN, 'You may not download this package.', ['reason' => 'forbidden']);
        }

        $range = $request->headers->get('Range');
        $logged = $request->isMethod('GET') && ($range === null || str_starts_with($range, 'bytes=0-'));
        $path = $this->container->packageDownloads()->open($actor, $file, $logged, $this->container->clock->now())
            ?? throw new HttpError(Response::HTTP_NOT_FOUND, 'This package does not exist.');

        $response = new BinaryFileResponse($path, headers: [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setContentDisposition('attachment', (string) $file);

        return $response;
    }
}
