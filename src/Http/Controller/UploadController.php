<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\Actor;
use Croon\Auth\Authenticator;
use Croon\Auth\Permission;
use Croon\Backups\BackupStore;
use Croon\Container;
use Croon\Content\UploadedValues;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\JsonBody;
use Croon\Http\SameOrigin;
use Croon\Media\Upload;
use Croon\Media\UploadTickets;
use Croon\Packages\PackageStore;
use Croon\Validation\ValidationFailed;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Files for the media library arrive in chunks, each a request small
 * enough for shared hosting's limits, before `assets.create` or
 * `assets.replace` turns them into an asset:
 *
 * - `POST /api/admin/uploads` with JSON `{name, size}` starts an upload
 *   (`size: too_large` above the project's limit) and answers `upload`
 *   and `chunkBytes`, the largest chunk the server takes; with
 *   `purpose: "package"`, an export package to import, which only those
 *   with the schema permission upload and which may be as large as
 *   `PackageStore::MAX_UPLOAD_BYTES`: kept with the upload, so only
 *   `packages.upload` takes it, never an asset operation; with
 *   `purpose: "backup"`, a backup to restore, which only those with the
 *   project permission upload, as large as packages, for
 *   `backups.upload`; with
 *   `purpose: "values"`, the JSON values of a record, which those with the
 *   content permission upload, up to `UploadedValues::MAX_BYTES`, for
 *   `records.create` or `records.update` to read;
 * - `POST /api/admin/uploads/{id}`, a multipart form with `offset` (where
 *   the chunk starts, the bytes received so far) and the `chunk` file,
 *   adds one and answers `upload`;
 * - `GET /api/admin/uploads/{id}` answers `upload`, with `received`, so an
 *   interrupted upload continues where it stopped;
 * - `DELETE /api/admin/uploads/{id}` abandons it.
 *
 * Authenticated as the admin API is, with `media.manage`, or `schema.manage`
 * for packages, `project.manage` for backups, or `content.manage` for values;
 * an upload is only ever seen by the actor who started it, and only while
 * they still have the permission its purpose needs. The requests about one
 * upload also take, as their bearer token, the ticket `uploads.start` issued
 * for it (`UploadTickets`), which acts as the actor who started it, with what
 * they may do now. Chunks are not operations, so they are not logged: the
 * operation that uses the upload is.
 */
final readonly class UploadController implements Controller
{
    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        $id = $request->attributes->get('id');
        $actor = $this->actor($request, is_string($id) ? $id : '');
        $uploads = $this->container->uploads();
        $chunkBytes = $this->container->uploadLimits()->chunkBytes;

        try {
            if (! is_string($id) || $id === '') {
                $body = JsonBody::decode($request);
                $name = $body['name'] ?? null;
                $size = $body['size'] ?? null;
                $purpose = in_array($body['purpose'] ?? null, [Upload::PACKAGE, Upload::BACKUP, Upload::VALUES], true) ? $body['purpose'] : Upload::MEDIA;
                $upload = $uploads->start(is_string($name) ? $name : '', is_int($size) ? $size : 0, $actor->id, $this->limit($actor, $purpose), $purpose);

                return self::respond($upload, $chunkBytes);
            }

            $upload = $uploads->find($id, $actor->id) ?? throw new HttpError(Response::HTTP_NOT_FOUND, 'This upload does not exist.');

            if (! self::mayUpload($actor, $upload->purpose, self::ticket($request) !== null)) {
                throw new HttpError(Response::HTTP_FORBIDDEN, 'You may not upload files.', ['reason' => 'forbidden']);
            }

            if ($request->isMethod('DELETE')) {
                $uploads->remove($upload);

                return new Response(status: Response::HTTP_NO_CONTENT, headers: ['Cache-Control' => 'no-store']);
            }

            if ($request->isMethod('POST')) {
                $upload = $uploads->append($upload, self::offset($request), self::chunk($request), $chunkBytes);
            }

            return self::respond($upload, $chunkBytes);
        } catch (ValidationFailed $exception) {
            throw new HttpError(Response::HTTP_UNPROCESSABLE_ENTITY, 'Some fields are invalid.', ['errors' => $exception->errors]);
        }
    }

    /**
     * The actor, once they may upload: signed in or with an API token that
     * may change data, and with a permission some upload needs
     * (`limit()` checks which a new upload needs, `mayUpload()` which one
     * under way does). A ticket stands for the actor it was issued to, for
     * the upload `$id` only: it starts no upload and reaches no other.
     */
    private function actor(Request $request, string $id): Actor
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        if (Authenticator::usesSessionCookie($request)) {
            SameOrigin::verify($request);
        }

        $ticket = self::ticket($request);
        $actor = ($ticket === null ? $this->container->authenticator()->authenticate($request) : $this->container->uploadTickets()->resolve($ticket, $id))
            ?? throw new HttpError(Response::HTTP_UNAUTHORIZED, 'Sign in or send an API token.');

        $allowed = self::mayUpload($actor, Upload::MEDIA, $ticket !== null)
            || self::mayUpload($actor, Upload::VALUES, $ticket !== null)
            || self::mayUpload($actor, Upload::PACKAGE, $ticket !== null)
            || self::mayUpload($actor, Upload::BACKUP, $ticket !== null);

        if (! $allowed || $actor->readOnly) {
            throw new HttpError(Response::HTTP_FORBIDDEN, 'You may not upload files.', ['reason' => $actor->readOnly ? 'read_only' : 'forbidden']);
        }

        return $actor;
    }

    /**
     * Whether `$actor` may send or use an upload for `$purpose`: a package with
     * `schema.manage` or a backup with `project.manage`, never with a ticket
     * (`uploads.start` issues none for them); values with `content.manage`; a
     * file for the media library with `media.manage`.
     */
    private static function mayUpload(Actor $actor, string $purpose, bool $ticket): bool
    {
        return match ($purpose) {
            Upload::PACKAGE => ! $ticket && $actor->can(Permission::ManageSchema),
            Upload::BACKUP => ! $ticket && $actor->can(Permission::ManageProject),
            Upload::VALUES => $actor->can(Permission::ManageContent),
            default => $actor->can(Permission::ManageMedia),
        };
    }

    /**
     * The upload ticket sent as the request's bearer token, if it is one.
     */
    private static function ticket(Request $request): ?string
    {
        $sent = preg_match('/^Bearer\s+(\S+)$/i', $request->headers->get('Authorization') ?? '', $match) === 1 ? $match[1] : '';

        return str_starts_with($sent, UploadTickets::PREFIX) ? $sent : null;
    }

    /**
     * The largest file `$actor` may upload for `$purpose`: the project's
     * limit for media, with `media.manage`, that of values, with
     * `content.manage`, that of packages, with `schema.manage`, or that of
     * backups, with `project.manage`.
     */
    private function limit(Actor $actor, string $purpose): int
    {
        if ($purpose === Upload::VALUES) {
            if (! $actor->can(Permission::ManageContent)) {
                throw new HttpError(Response::HTTP_FORBIDDEN, 'You may not upload values.', ['reason' => 'forbidden']);
            }

            return UploadedValues::MAX_BYTES;
        }

        if ($purpose === Upload::BACKUP) {
            if (! $actor->can(Permission::ManageProject)) {
                throw new HttpError(Response::HTTP_FORBIDDEN, 'You may not upload backups.', ['reason' => 'forbidden']);
            }

            return BackupStore::MAX_UPLOAD_BYTES;
        }

        if ($purpose !== Upload::PACKAGE) {
            if (! $actor->can(Permission::ManageMedia)) {
                throw new HttpError(Response::HTTP_FORBIDDEN, 'You may not upload files.', ['reason' => 'forbidden']);
            }

            return $this->container->projectSettings()->get()->maxUploadBytes();
        }

        if (! $actor->can(Permission::ManageSchema)) {
            throw new HttpError(Response::HTTP_FORBIDDEN, 'You may not upload packages.', ['reason' => 'forbidden']);
        }

        return PackageStore::MAX_UPLOAD_BYTES;
    }

    /**
     * @throws ValidationFailed
     */
    private static function offset(Request $request): int
    {
        $offset = $request->request->get('offset');

        if (! is_string($offset) || preg_match('/^(0|[1-9][0-9]{0,15})$/D', $offset) !== 1) {
            throw new ValidationFailed(['offset' => $offset === null ? 'required' : 'invalid']);
        }

        return (int) $offset;
    }

    /**
     * The chunk's temporary file. One larger than PHP accepts arrives
     * without its file.
     *
     * @throws ValidationFailed
     */
    private static function chunk(Request $request): string
    {
        $chunk = $request->files->get('chunk');

        if (! $chunk instanceof UploadedFile) {
            throw new ValidationFailed(['chunk' => 'required']);
        }

        if (! $chunk->isValid()) {
            throw new ValidationFailed(['chunk' => in_array($chunk->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'too_large' : 'invalid']);
        }

        return $chunk->getPathname();
    }

    private static function respond(Upload $upload, int $chunkBytes): JsonResponse
    {
        return new JsonResponse(['upload' => $upload->toArray(), 'chunkBytes' => $chunkBytes], headers: ['Cache-Control' => 'no-store']);
    }
}
