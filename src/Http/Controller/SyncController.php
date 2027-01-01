<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Container;
use Croon\Content\Query\ContentQuery;
use Croon\Http\ContentAccess;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Schema\Model;
use Croon\Schema\SchemaInvalid;
use Croon\Sync\SyncCursor;
use Croon\Sync\SyncReader;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The sync API, `GET /api/sync`: what changed in the content a site
 * may read since its `cursor`, so a static build fetches only the changes.
 * Access is the Content API's: models with `publicRead` for anyone, every
 * model with a content token, drafts with a preview token. Parameters:
 * `cursor` (left out to start with every record), `locale` and `preview`
 * (fixed by the cursor once it exists), `limit` (1 to 100, default 100),
 * and `payload` (`full`, the default, or `minimal` for IDs only).
 */
final readonly class SyncController implements Controller
{
    private const array PARAMETERS = ['cursor', 'locale', 'preview', 'limit', 'payload', 'placeholders'];

    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return new Response(status: Response::HTTP_NO_CONTENT, headers: ContentAccess::CORS);
        }

        try {
            return $this->sync($request);
        } catch (HttpError $error) {
            return ContentAccess::problem($error);
        }
    }

    private function sync(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        $token = ContentAccess::token($request, $this->container);

        try {
            $schema = $this->container->liveSchema()->load();
        } catch (SchemaInvalid) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'The content structure is being updated. Try again shortly.');
        }

        $query = $request->query->all();
        $errors = ContentQuery::unknown($query, self::PARAMETERS);

        foreach (self::PARAMETERS as $key) {
            if (array_key_exists($key, $query) && ! is_string($query[$key])) {
                $errors[$key] = 'invalid';
                unset($query[$key]);
            }
        }

        $locale = $query['locale'] ?? null;
        $preview = $query['preview'] ?? null;
        $limit = $query['limit'] ?? (string) SyncReader::DEFAULT_LIMIT;
        $payload = $query['payload'] ?? 'full';
        $placeholders = $query['placeholders'] ?? 'false';
        $cursor = null;

        if ($preview !== null && ! in_array($preview, ['true', 'false'], true)) {
            $errors['preview'] = 'invalid';
        }

        if (! is_string($limit) || preg_match('/^[1-9][0-9]{0,2}$/D', $limit) !== 1 || (int) $limit > SyncReader::DEFAULT_LIMIT) {
            $errors['limit'] = 'invalid';
        }

        if (! in_array($payload, ['full', 'minimal'], true)) {
            $errors['payload'] = 'invalid';
        }

        if (! in_array($placeholders, ['true', 'false'], true)) {
            $errors['placeholders'] = 'invalid';
        }

        if (is_string($query['cursor'] ?? null)) {
            $cursor = SyncCursor::decode($query['cursor']);

            if ($cursor === null) {
                $errors['cursor'] = 'invalid';
            } elseif ($locale !== null && $locale !== $cursor->locale) {
                $errors['locale'] = 'cursor_mismatch';
            } elseif ($preview !== null && ($preview === 'true') !== $cursor->preview) {
                $errors['preview'] = 'cursor_mismatch';
            }
        }

        $locale = $cursor !== null ? $cursor->locale : (is_string($locale) ? $locale : $schema->primaryLocale());
        $preview = $cursor !== null ? $cursor->preview : $preview === 'true';
        $known = $schema->locale($locale);

        // Hidden languages are read only in previews; a language made hidden
        // or removed since the cursor started cannot be followed further.
        if (! isset($errors['locale']) && ($known === null || (! $known->isPublic() && ! $preview))) {
            $errors['locale'] = 'invalid';
        }

        if ($errors !== []) {
            throw new HttpError(Response::HTTP_BAD_REQUEST, 'Some query parameters are invalid.', ['errors' => $errors]);
        }

        if ($preview && $token?->preview !== true) {
            throw new HttpError(Response::HTTP_FORBIDDEN, 'Previewing drafts needs a preview token.');
        }

        $sync = $this->container->syncReader();

        if ($cursor === null) {
            $cursor = $sync->start($schema, $locale, $preview);
        } elseif ($sync->expired($cursor)) {
            throw new HttpError(Response::HTTP_GONE, 'The cursor is older than the change log keeps. Sync again without a cursor.', ['reason' => 'cursor_expired']);
        }

        $body = $sync->read(
            $schema,
            $cursor,
            $this->container->contentReader($request->getSchemeAndHttpHost() . $request->getBasePath()),
            static fn(Model $model): bool => $model->publicRead || $token !== null,
            is_string($limit) ? (int) $limit : SyncReader::DEFAULT_LIMIT,
            $payload === 'full',
            $placeholders === 'true',
        );

        return new JsonResponse($body, headers: ContentAccess::CORS + [
            'Cache-Control' => 'private, no-store',
            'Vary' => 'Authorization',
        ]);
    }
}
