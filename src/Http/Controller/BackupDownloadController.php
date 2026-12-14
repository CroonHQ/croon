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
 * `GET /api/admin/backups/{file}`: downloads a finished backup, streamed
 * from `storage/backups/` as an attachment, with ranges so a broken
 * download resumes. Only people signed in to the panel with the project
 * permission (admins) may download: a backup holds every record and
 * person of the project, so API tokens, which leave the browser, are
 * refused (`sessions_only`). Each download is logged once, not for the
 * requests that resume it.
 */
final readonly class BackupDownloadController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        if ($request->headers->has('Authorization')) {
            throw new HttpError(Response::HTTP_FORBIDDEN, 'Backups are downloaded from the panel only.', ['reason' => 'sessions_only']);
        }

        if (! Authenticator::usesSessionCookie($request)) {
            throw new HttpError(Response::HTTP_UNAUTHORIZED, 'Sign in to download backups.');
        }

        SameOrigin::verify($request);
        $actor = $this->container->authenticator()->authenticate($request)
            ?? throw new HttpError(Response::HTTP_UNAUTHORIZED, 'Sign in to download backups.');

        if ($actor->type !== ActorType::User || ! $actor->can(Permission::ManageProject)) {
            throw new HttpError(Response::HTTP_FORBIDDEN, 'You may not download backups.', ['reason' => 'forbidden']);
        }

        $file = $request->attributes->get('file');
        $range = $request->headers->get('Range');
        $logged = $request->isMethod('GET') && ($range === null || str_starts_with($range, 'bytes=0-'));
        $path = is_string($file) ? $this->container->backupDownloads()->open($actor, $file, $logged, $this->container->clock->now()) : null;

        if ($path === null) {
            throw new HttpError(Response::HTTP_NOT_FOUND, 'This backup does not exist.');
        }

        $response = new BinaryFileResponse($path, headers: [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setContentDisposition('attachment', (string) $file);

        return $response;
    }
}
