<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Container;
use Croon\Extension\AnswersTooLarge;
use Croon\Extension\PrivateFile;
use Croon\Extension\PublicAnswer;
use Croon\Extension\PublicEndpoint;
use Croon\Extension\PublicRequest;
use Croon\Extension\PublicUpload;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Http\ProblemResponse;
use Croon\Http\Routes;
use Croon\Log\ErrorLogLogger;
use Croon\Media\ImageLimits;
use JsonException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Serves the public endpoints packages register (`/api/{name}` and below,
 * see `Croon\Extension\PublicEndpoint`), such as Pro's forms, which sites
 * call from the browser. Croon does what every endpoint needs, so none can
 * get it wrong: CORS for any origin (they never depend on cookies) on
 * every answer but a private file's, a
 * preflight answer, a cap on the body (`MAXIMUM_JSON_BYTES` for JSON, PHP's
 * `post_max_size` for forms and files, and `MAXIMUM_JSON_BYTES` for a
 * form's fields without its files; an endpoint may answer a body or file
 * PHP refused itself, see `AnswersTooLarge`), reading a JSON, form, or
 * multipart body, deleting the uploaded files once the endpoint answered,
 * streaming a private file the endpoint answers with (`PublicAnswer::file()`),
 * `Cache-Control: no-store` on what a POST gets, and a 500 without details
 * for whatever the endpoint throws, which is logged.
 */
final readonly class PublicEndpointController implements Controller
{
    public const array CORS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, HEAD, POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Authorization',
        'Access-Control-Max-Age' => '86400',
    ];

    /**
     * The types a private file is sent as; any other is sent as
     * `application/octet-stream`, so a browser never runs what a visitor
     * uploaded (HTML, SVG, scripts) with the installation's origin.
     */
    public const array DOWNLOAD_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
        'text/plain',
        'text/csv',
        'application/zip',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
    ];

    /** The largest JSON body an endpoint is given. */
    public const int MAXIMUM_JSON_BYTES = 1_048_576;

    /** The largest form or multipart body when PHP sets no `post_max_size`. */
    public const int MAXIMUM_FORM_BYTES = 67_108_864;

    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        try {
            $endpoint = $this->endpoint($request);

            if ($request->isMethod('OPTIONS')) {
                return new Response(status: Response::HTTP_NO_CONTENT, headers: self::CORS);
            }

            $discarded = self::bodyTooLarge($request);
            $refused = $discarded ? [] : self::filesTooLarge($request->files->all());
            $largeBodies = $endpoint instanceof AnswersTooLarge && ($discarded || $refused !== []) ? $endpoint : null;

            if ($largeBodies === null && ($discarded || $refused !== [])) {
                throw new HttpError(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $discarded ? 'The body is too large.' : 'A file is too large.');
            }

            $public = $discarded ? self::publicRequest($request) : $this->read($request);

            try {
                $services = $this->container->extensionServices();
                $answer = $largeBodies === null
                    ? $endpoint->handle($public, $services)
                    : $largeBodies->tooLarge($public, $refused, $services);
            } catch (Throwable $exception) {
                (new ErrorLogLogger())->error($exception->getMessage(), ['exception' => $exception]);

                throw new HttpError(Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            return $this->respond($answer, $request);
        } catch (HttpError $error) {
            $response = ProblemResponse::create($error->status, $error->detail, $error->extensions);
            $response->headers->add(self::CORS);

            return $response;
        } catch (Throwable $exception) {
            // Whatever fails around the endpoint is told to the browser too, without details.
            (new ErrorLogLogger())->error($exception->getMessage(), ['exception' => $exception]);
            $response = ProblemResponse::create(Response::HTTP_INTERNAL_SERVER_ERROR);
            $response->headers->add(self::CORS);

            return $response;
        } finally {
            foreach ($request->files->all() as $uploaded) {
                self::removeUploaded($uploaded);
            }
        }
    }

    /**
     * @throws HttpError 503 before Croon is installed, 404 for a name no package registered
     */
    private function endpoint(Request $request): PublicEndpoint
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        $name = $request->attributes->get(Routes::ENDPOINT);

        return $this->container->catalogs()->publicEndpoints()[is_string($name) ? $name : ''] ?? throw new HttpError(Response::HTTP_NOT_FOUND);
    }

    /**
     * The request as the endpoint gets it, its body checked and read.
     *
     * @throws HttpError 413 for a body over the cap, 415 for one of another type, 400 for one that cannot be read
     */
    private function read(Request $request): PublicRequest
    {
        $json = null;
        $fields = [];
        $files = [];
        $length = $request->headers->get('Content-Length');
        $format = $request->getContentTypeFormat();

        if ($format === 'form') {
            $fields = $request->request->all();

            if (strlen(json_encode($fields, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)) > self::MAXIMUM_JSON_BYTES) {
                throw new HttpError(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'The body is too large.');
            }

            $files = self::uploads($request->files->all());
        } elseif ($request->isMethod('POST') || ($length !== null && $length !== '0')) {
            if (is_numeric($length) && (int) $length > self::MAXIMUM_JSON_BYTES) {
                throw new HttpError(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'The body is too large.');
            }

            $json = $this->json($request, $format);
        }

        return self::publicRequest($request, $json, $fields, $files);
    }

    /**
     * Whether a form or multipart body is over the cap: PHP discards one
     * over its `post_max_size`.
     */
    private static function bodyTooLarge(Request $request): bool
    {
        $length = $request->headers->get('Content-Length');
        $post = ImageLimits::bytes((string) ini_get('post_max_size'));

        return $request->getContentTypeFormat() === 'form'
            && is_numeric($length)
            && (int) $length > ($post > 0 ? $post : self::MAXIMUM_FORM_BYTES);
    }

    /**
     * The form fields with a file over PHP's limit, which did not keep it.
     *
     * @param  array<mixed>  $files  as PHP gives them, nested for `cv[]`
     * @return list<string>
     */
    private static function filesTooLarge(array $files): array
    {
        return array_map(strval(...), array_keys(array_filter($files, self::holdsTooLarge(...))));
    }

    private static function holdsTooLarge(mixed $file): bool
    {
        return is_array($file)
            ? array_filter($file, self::holdsTooLarge(...)) !== []
            : $file instanceof UploadedFile && self::isTooLarge($file);
    }

    private static function isTooLarge(UploadedFile $file): bool
    {
        return in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
    }

    /**
     * @param  array<mixed>|null  $json
     * @param  array<mixed>  $fields
     * @param  list<PublicUpload>  $files
     */
    private static function publicRequest(Request $request, ?array $json = null, array $fields = [], array $files = []): PublicRequest
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower($name)] = implode(', ', array_filter($values, is_string(...)));
        }

        $path = $request->attributes->get('path');

        return new PublicRequest(
            $request->getMethod(),
            is_string($path) ? trim($path, '/') : '',
            $request->query->all(),
            $json,
            $fields,
            $files,
            (string) $request->getClientIp(),
            $headers,
        );
    }

    /**
     * A JSON body that is an object or a list, or null for an empty one.
     *
     * @return array<mixed>|null
     *
     * @throws HttpError
     */
    private function json(Request $request, ?string $format): ?array
    {
        $content = $request->getContent();

        if ($content === '') {
            return null;
        }

        if ($format !== 'json') {
            throw new HttpError(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, 'Send JSON, a form, or multipart form data.');
        }

        if (strlen($content) > self::MAXIMUM_JSON_BYTES) {
            throw new HttpError(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, 'The body is too large.');
        }

        try {
            $decoded = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpError(Response::HTTP_BAD_REQUEST, 'The body is not valid JSON.');
        }

        return is_array($decoded) ? $decoded : throw new HttpError(Response::HTTP_BAD_REQUEST, 'The body must be a JSON object or list.');
    }

    /**
     * The files PHP kept of a multipart body, each with the field it was sent as.
     *
     * @param  array<mixed>  $files  as PHP gives them, nested for `cv[]`
     * @return list<PublicUpload>
     *
     * @throws HttpError 400 for a file that did not arrive whole
     */
    private static function uploads(array $files, ?string $field = null): array
    {
        $uploads = [];

        foreach ($files as $key => $file) {
            $name = $field ?? (string) $key;

            if (is_array($file)) {
                $uploads = [...$uploads, ...self::uploads($file, $name)];

                continue;
            }

            if (! $file instanceof UploadedFile || self::isTooLarge($file)) {
                continue;
            }

            if (! $file->isValid()) {
                throw new HttpError(Response::HTTP_BAD_REQUEST, 'A file did not arrive whole.');
            }

            $size = $file->getSize();
            $uploads[] = new PublicUpload(
                $name,
                basename(str_replace('\\', '/', $file->getClientOriginalName())),
                $file->getClientMimeType(),
                is_int($size) ? $size : 0,
                $file->getPathname(),
            );
        }

        return $uploads;
    }

    /**
     * @throws HttpError 404 for a file no longer on disk
     */
    private function respond(PublicAnswer $answer, Request $request): Response
    {
        if ($answer->file !== null) {
            return self::download($answer->file);
        }

        $response = new JsonResponse($answer->body, $answer->status, $answer->headers);
        $response->headers->add(self::CORS);

        if ($request->isMethod('POST') && ! array_key_exists('cache-control', array_change_key_case($answer->headers))) {
            $response->headers->set('Cache-Control', 'no-store');
        }

        return $response;
    }

    /**
     * A private file as an attachment, streamed from disk: its type only
     * when browsers never run it (`DOWNLOAD_TYPES`), never sniffed, cached,
     * or run with the installation's origin (`sandbox`), and without CORS
     * headers, so no other site's script can read it.
     *
     * @throws HttpError 404 for a file no longer on disk
     */
    private static function download(PrivateFile $file): Response
    {
        if (! is_file($file->path) || ! is_readable($file->path)) {
            throw new HttpError(Response::HTTP_NOT_FOUND);
        }

        $type = strtolower(trim(explode(';', $file->type)[0]));
        $response = new BinaryFileResponse($file->path, headers: [
            'Content-Type' => in_array($type, self::DOWNLOAD_TYPES, true) ? $type : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
        ], autoEtag: false, autoLastModified: false);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Content-Disposition', self::attachment($file->name));

        return $response;
    }

    /**
     * `Content-Disposition: attachment` for `$name` (RFC 6266): the name
     * in UTF-8 (`filename*`), and an ASCII one for clients that only read
     * `filename`, without control characters, quotes, or path separators.
     */
    private static function attachment(string $name): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u', '', $name));
        $clean = $clean === '' ? 'file' : $clean;
        $ascii = trim((string) preg_replace('/[^A-Za-z0-9 ._()\-]+/', '_', $clean), ' ');

        return HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $clean, $ascii === '' ? 'file' : $ascii);
    }

    /**
     * Deletes a file PHP received that the request still holds, nested or
     * not. One PHP did not receive itself is left alone: its path is whatever
     * the request claimed, and may be a file of the server.
     */
    private static function removeUploaded(mixed $uploaded): void
    {
        if (is_array($uploaded)) {
            foreach ($uploaded as $file) {
                self::removeUploaded($file);
            }

            return;
        }

        if ($uploaded instanceof UploadedFile && $uploaded->isValid() && is_file($uploaded->getPathname())) {
            unlink($uploaded->getPathname());
        }
    }
}
