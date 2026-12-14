<?php

declare(strict_types=1);

namespace Croon\Http\Controller;

use Croon\Auth\Permission;
use Croon\Container;
use Croon\Content\Query\ContentQuery;
use Croon\Content\Versions;
use Croon\Http\ContentAccess;
use Croon\Http\Controller;
use Croon\Http\HttpError;
use Croon\Schema\Locale;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Schema\SchemaInvalid;
use Croon\Seo\SeoPresenter;
use Croon\Validation\ValidationFailed;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Content API that sites read: `GET /api/content` describes the site
 * (its languages and its SEO defaults in one language), `GET /api/content/{model}` lists a collection (or returns
 * a singleton's record), and `GET /api/content/{model}/{id}` returns one
 * record.
 *
 * Models with `publicRead` are open to anyone; the others need a content
 * token (`Authorization: Bearer crt_…`) or a preview credential
 * (`crp_…`). `preview=true` serves drafts: of every model with a preview
 * token, and only of the models the person's role reads with a preview
 * credential, published versions of the rest. Responses allow any origin,
 * since they never depend on cookies.
 */
final readonly class ContentController implements Controller
{
    /**
     * How long anyone may keep a public response: fresh for a minute, and
     * for a day when Croon cannot answer (an update, a server that is down),
     * so a cache between Croon and the site keeps the site up meanwhile.
     */
    public const string PUBLIC_CACHE = 'public, max-age=60, stale-while-revalidate=60, stale-if-error=86400';

    public function __construct(private Container $container) {}

    public function __invoke(Request $request): Response
    {
        if ($request->isMethod('OPTIONS')) {
            return new Response(status: Response::HTTP_NO_CONTENT, headers: ContentAccess::CORS);
        }

        // Errors carry the CORS headers too, so browsers can read them.
        try {
            return $this->read($request);
        } catch (HttpError $error) {
            return ContentAccess::problem($error);
        }
    }

    private function read(Request $request): Response
    {
        if (! $this->container->installed()) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'Croon is not installed yet.');
        }

        $previewer = ContentAccess::previewer($request, $this->container);
        $token = $previewer === null ? ContentAccess::token($request, $this->container) : null;
        $authorized = $token !== null || $previewer !== null;
        $previews = $token?->preview === true || $previewer !== null;

        try {
            $schema = $this->container->liveSchema()->load();
        } catch (SchemaInvalid) {
            throw new HttpError(Response::HTTP_SERVICE_UNAVAILABLE, 'The content structure is being updated. Try again shortly.');
        }

        $apiKey = $request->attributes->get('model');
        $baseUrl = $request->getSchemeAndHttpHost() . $request->getBasePath();

        if ($apiKey === '') {
            return $this->respond($this->site($schema, $previews, $request->query->all(), $baseUrl), $authorized);
        }

        $model = is_string($apiKey) ? $schema->modelByApiKey($apiKey) : null;

        if ($model === null || ! $model->kind->holdsContent()) {
            throw new HttpError(Response::HTTP_NOT_FOUND, 'This content type does not exist.');
        }

        $canRead = static fn(Model $model): bool => $model->publicRead || $authorized;

        if (! $canRead($model)) {
            throw new HttpError(Response::HTTP_UNAUTHORIZED, 'Reading this content type needs a content token.');
        }

        $id = $request->attributes->get('id');
        $list = $model->kind !== ModelKind::Singleton && ($id === null || $id === '');

        try {
            $query = ContentQuery::parse($request->query->all(), $model, $schema, $this->container->schemaReader()->types(), $list);
        } catch (ValidationFailed $exception) {
            throw new HttpError(Response::HTTP_BAD_REQUEST, 'Some query parameters are invalid.', ['errors' => $exception->errors]);
        }

        if ($query->preview && ! $previews) {
            throw self::previewRefused();
        }

        $versions = match (true) {
            ! $query->preview => Versions::published(),
            $previewer === null => Versions::drafts(),
            default => Versions::draftsOf(static fn(string $modelId): bool => $previewer->can(Permission::ManageContent) && $previewer->access->scope->reads($modelId)),
        };

        $reader = $this->container->contentReader($baseUrl);
        $body = is_string($id) && $id !== ''
            ? $reader->record($model, $schema, $query, $canRead, $versions, $id) ?? throw new HttpError(Response::HTTP_NOT_FOUND, 'This record does not exist.')
            : $reader->model($model, $schema, $query, $canRead, $versions);

        return $this->respond($body, $authorized);
    }

    /**
     * The languages a site can show, for language switchers, and its SEO
     * defaults in the language asked for (`locale`, the primary one by
     * default), with their images as assets. With `preview=true`, preview
     * tokens and credentials also see hidden languages, so a site can be
     * tried before launching one.
     *
     * @param  array<mixed>  $query  decoded query string
     * @return array{primaryLocale: string, locales: list<Locale>, seo: array<string, mixed>}
     */
    private function site(Schema $schema, bool $previews, array $query, string $baseUrl): array
    {
        $errors = ContentQuery::unknown($query, ['locale', 'preview']);
        $preview = $query['preview'] ?? 'false';

        if (! in_array($preview, ['true', 'false'], true)) {
            $errors['preview'] = 'invalid';
        }

        $preview = $preview === 'true';
        $locale = $query['locale'] ?? $schema->primaryLocale();
        $known = is_string($locale) ? $schema->locale($locale) : null;

        if ($known === null || (! $known->isPublic() && ! $preview)) {
            $errors['locale'] = 'invalid';
        }

        if ($errors !== [] || $known === null) {
            throw new HttpError(Response::HTTP_BAD_REQUEST, 'Some query parameters are invalid.', ['errors' => $errors]);
        }

        if ($preview && ! $previews) {
            throw self::previewRefused();
        }

        $defaults = $this->container->settings()->seoDefaults();
        $seo = new SeoPresenter($defaults, $defaults->noIndexIn($this->container->config()->environment), $known->code, $schema->primaryLocale());
        $presenter = $this->container->assetPresenter($baseUrl);
        $assets = [];

        foreach ($this->container->assets()->findMany($seo->assetIds()) as $id => $asset) {
            $assets[$id] = $presenter->forSite($asset, $known->code, $schema->primaryLocale());
        }

        return [
            'primaryLocale' => $schema->primaryLocale(),
            'locales' => $preview ? $schema->locales : $schema->publicLocales(),
            'seo' => $seo->site(static fn(string $id): mixed => $assets[$id] ?? null),
        ];
    }

    private static function previewRefused(): HttpError
    {
        return new HttpError(Response::HTTP_FORBIDDEN, 'Previewing drafts needs a preview token.');
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function respond(array $body, bool $withToken): JsonResponse
    {
        return new JsonResponse($body, headers: ContentAccess::CORS + [
            'Cache-Control' => $withToken ? 'private, no-store' : self::PUBLIC_CACHE,
            'Vary' => 'Authorization',
        ]);
    }
}
