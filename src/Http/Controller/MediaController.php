<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Container;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Media\Asset;
use Croon\Media\AssetKind;
use Croon\Media\DerivedImages;
use Croon\Media\SvgSanitizer;
use Croon\Media\Variant;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Media addresses that are not a file: the web server serves the files of
 * `media/` itself and sends a missing one here.
 *
 * - `GET /media/{id}/r{revision}/{variant}/{file}`, a derived image not made
 *   yet: it is made, saved where the web server finds it from then on, and
 *   served. Only allowed sizes and formats of images the server can
 *   process exist (`Variant`, `DerivedImages`); anything else is 404, so
 *   nobody can fill the disk. An image too large to process, one whose
 *   processing killed an earlier request, or one that is never processed,
 *   such as an SVG, redirects to its original.
 * - `GET /media/{id}/r{revision}/{file}`, an original: a file of no known
 *   type, always served here, as a download; one stored before
 *   revisions were part of the path is moved there and served, and so is
 *   an SVG on a server that sends it here (PHP's built-in server in
 *   development), with the headers the web server gives media files.
 * - Addresses of an earlier revision or name (`/media/{id}/{file}` too)
 *   redirect permanently to the same original or size of the current
 *   revision, so links in sites built earlier keep working.
 *
 * Every file and redirect allows any origin, as the web server's rules do
 * for the files it serves: media is public, and a site on another domain
 * may read an image into a canvas or a WebGL texture.
 *
 * Requests for sizes not made yet each take a PHP process while they make
 * theirs: a page showing many new sizes at once makes them in parallel the
 * first time. Requests for the same size take turns, so each is made once.
 */
final readonly class MediaController implements Controller
{
    /** Paths name one revision of one file, so they never change. */
    public const string CACHE = 'public, max-age=31536000, immutable';

    /** What an SVG opened on its own address may do: draw with its own styles, and nothing else. */
    public const string SVG_POLICY = "default-src 'none'; style-src 'unsafe-inline'; sandbox";

    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        $response = $this->answer($request);
        $response->headers->set('Access-Control-Allow-Origin', '*');

        return $response;
    }

    private function answer(Request $request): Response
    {
        $id = $request->attributes->getString('id');
        $asset = $this->container->installed() ? $this->container->assets()->find($id) : null;

        if ($asset === null) {
            throw new HttpError(Response::HTTP_NOT_FOUND);
        }

        $base = $request->getBasePath();
        $file = $request->attributes->getString('file');
        $current = $request->attributes->getString('revision') === "r{$asset->revision}";

        if ($request->attributes->getString('variant') === '') {
            if (! $current || $file !== basename($asset->path())) {
                return self::moved("{$base}/{$asset->path()}");
            }

            return $this->original($asset);
        }

        $variant = Variant::parse($request->attributes->getString('variant'));

        if ($asset->kind !== AssetKind::Image || $variant === null) {
            throw new HttpError(Response::HTTP_NOT_FOUND);
        }

        $derived = $this->container->derivedImages();
        $format = pathinfo($file, PATHINFO_EXTENSION);

        if (! $derived->derivable($asset)) {
            // Served as uploaded: an SVG, an image too large to process, or a server without an image extension.
            return new RedirectResponse("{$base}/{$asset->path()}", headers: ['Cache-Control' => 'no-cache']);
        }

        if (! $current || pathinfo($file, PATHINFO_FILENAME) !== $asset->stem()) {
            return self::moved("{$base}/media/{$asset->id}/r{$asset->revision}/{$variant->segment()}/{$asset->stem()}.{$format}");
        }

        // A failure to process the image is a server error, logged by the kernel.
        $path = $derived->path($asset, $variant, $format);

        if ($path === null && $derived->abandoned($asset, $variant, $format)) {
            return new RedirectResponse("{$base}/{$asset->path()}", headers: ['Cache-Control' => 'no-cache']);
        }

        if ($path === null) {
            throw new HttpError(Response::HTTP_NOT_FOUND);
        }

        return new BinaryFileResponse($path, headers: [
            'Content-Type' => DerivedImages::MEDIA_TYPES[$format] ?? 'application/octet-stream',
            'Cache-Control' => self::CACHE,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * An original the web server did not find at its address: a file of no
     * known type, or one stored before revisions were part of the path,
     * which moves where its revision puts it now. It is served with the headers the web server gives media files.
     */
    private function original(Asset $asset): Response
    {
        $files = $this->container->mediaFiles();
        $files->settle($asset);
        $path = $files->originalPath($asset);

        if (! is_file($path)) {
            throw new HttpError(Response::HTTP_NOT_FOUND);
        }

        $response = new BinaryFileResponse($path, headers: [
            'Content-Type' => $asset->mime,
            'Cache-Control' => self::CACHE,
            'X-Content-Type-Options' => 'nosniff',
        ]);

        // Documents and files are downloaded, never opened as pages of the site; an SVG runs and loads nothing.
        if ($asset->isDownload()) {
            $response->setContentDisposition('attachment', $asset->file);
        } elseif ($asset->mime === SvgSanitizer::MIME) {
            $response->headers->set('Content-Security-Policy', self::SVG_POLICY);
        }

        return $response;
    }

    private static function moved(string $location): RedirectResponse
    {
        return new RedirectResponse($location, Response::HTTP_MOVED_PERMANENTLY, ['Cache-Control' => 'public, max-age=86400']);
    }
}
