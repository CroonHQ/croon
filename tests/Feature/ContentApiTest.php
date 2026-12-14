<?php

declare(strict_types=1);

use Croon\Support\Uuid;
use Croon\Tests\Support\ContentFixture;
use Symfony\Component\HttpFoundation\Response;

/**
 * IDs of the records in a Content API list response, in order.
 *
 * @return list<mixed>
 */
function listedIds(Response $response): array
{
    $data = json($response, 'data');

    return is_array($data) ? array_column($data, 'id') : [];
}

it('serves published records of public models to anyone', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $content->record($content->categoryModel, ['name' => 'Draft only'], publish: false);

    $response = $content->get('/api/content/category');

    expect($response->getStatusCode())->toBe(200)
        ->and(listedIds($response))->toBe([$tech])
        ->and(json($response, 'data.0'))->toMatchArray(['id' => $tech, 'model' => 'category', 'name' => 'Tech'])
        ->and(json($response, 'meta'))->toBe(['total' => 1, 'limit' => 20, 'offset' => 0])
        ->and($response->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($response->headers->get('Cache-Control'))->toContain('public')
        ->and($response->headers->get('Cache-Control'))->toContain('max-age=60')
        ->and($response->headers->get('Cache-Control'))->toContain('stale-if-error=86400');
});

it('serves empty lists as empty lists, and an empty single value as null', function (): void {
    $content = ContentFixture::create();
    $button = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'button', 'kind' => 'block', 'label' => 'Button']), 'model.id');
    $buttonId = is_string($button) ? $button : '';
    $content->addField($buttonId, ['apiKey' => 'label', 'type' => 'text', 'label' => 'Label']);
    $content->addField($buttonId, ['apiKey' => 'related', 'type' => 'relations', 'label' => 'Related', 'settings' => ['models' => [$content->categoryModel]]]);
    $content->addField($content->categoryModel, ['apiKey' => 'parents', 'type' => 'relations', 'label' => 'Parents', 'settings' => ['models' => [$content->categoryModel]]]);
    $content->addField($content->categoryModel, ['apiKey' => 'parent', 'type' => 'relation', 'label' => 'Parent', 'settings' => ['models' => [$content->categoryModel]]]);
    $content->addField($content->categoryModel, ['apiKey' => 'photos', 'type' => 'gallery', 'label' => 'Photos']);
    $content->addField($content->categoryModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $content->addField($content->categoryModel, ['apiKey' => 'colours', 'type' => 'multiSelect', 'label' => 'Colours', 'settings' => ['options' => [['value' => 'red', 'label' => 'Red']]]]);
    $content->addField($content->categoryModel, ['apiKey' => 'buttons', 'type' => 'blocks', 'label' => 'Buttons', 'settings' => ['models' => [$buttonId]]]);
    $content->addField($content->categoryModel, ['apiKey' => 'hero', 'type' => 'blocks', 'label' => 'Hero', 'settings' => ['models' => [$buttonId], 'single' => true]]);
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $news = $content->record($content->categoryModel, ['name' => 'News', 'buttons' => [['type' => $buttonId, 'values' => ['label' => 'Read']]]]);

    $empty = (string) $content->get("/api/content/category/{$tech}")->getContent();
    $inner = (string) $content->get("/api/content/category/{$news}?include=buttons")->getContent();

    expect($empty)->toContain('"parents":[]', '"photos":[]', '"colours":[]', '"buttons":[]', '"parent":null', '"cover":null', '"hero":null')
        ->and($inner)->toContain('"label":"Read","related":[]');
});

it('writes decimals in their shortest form whatever the host sets', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'rating', 'type' => 'number', 'label' => 'Rating']);
    $tech = $content->record($content->categoryModel, ['name' => 'Tech', 'rating' => 0.5256]);
    $precision = (string) ini_get('serialize_precision');
    ini_set('serialize_precision', '17');

    try {
        $answer = (string) $content->get("/api/content/category/{$tech}")->getContent();
    } finally {
        ini_set('serialize_precision', $precision);
    }

    expect($answer)->toContain('"rating":0.5256,');
});

it('needs a content token for other models', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola']]);

    expect($content->get('/api/content/news')->getStatusCode())->toBe(401)
        ->and($content->get('/api/content/news', 'crt_wrong')->getStatusCode())->toBe(401)
        ->and($content->get('/api/content/news', $content->contentToken())->getStatusCode())->toBe(200);
});

it('never accepts admin tokens as content tokens', function (): void {
    $content = ContentFixture::create();
    $admin = json(operation($content->paths, $content->session, 'tokens.create', ['name' => 'Agent', 'role' => 'admin']), 'secret');

    expect($content->get('/api/content/news', is_string($admin) ? $admin : '')->getStatusCode())->toBe(401);
});

it('shows drafts only to preview tokens', function (): void {
    $content = ContentFixture::create();
    $draft = $content->record($content->newsModel, ['title' => ['ca' => 'Esborrany']], publish: false);

    expect(listedIds($content->get('/api/content/news', $content->contentToken())))->toBe([])
        ->and($content->get('/api/content/news?preview=true', $content->contentToken())->getStatusCode())->toBe(403)
        ->and(listedIds($content->get('/api/content/news?preview=true', $content->contentToken(preview: true))))->toBe([$draft]);
});

it('answers in the requested language, falling back to the primary one', function (): void {
    $content = ContentFixture::create();
    $token = $content->contentToken();
    $translated = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    // Published while English was hidden, which sites now read in Catalan.
    $content->localeStatuses(['en' => 'hidden']);
    $catalanOnly = $content->record($content->newsModel, ['title' => ['ca' => 'Només català']]);
    $content->localeStatuses(['en' => 'public']);

    expect(json($content->get("/api/content/news/{$translated}?locale=en", $token), 'data.title'))->toBe('Hello')
        ->and(json($content->get("/api/content/news/{$translated}", $token), 'data.title'))->toBe('Hola')
        ->and(json($content->get("/api/content/news/{$catalanOnly}?locale=en", $token), 'data.title'))->toBe('Només català')
        ->and($content->get('/api/content/news?locale=fr', $token)->getStatusCode())->toBe(400);
});

it('serves hidden languages only to previews', function (): void {
    $content = ContentFixture::create();
    $record = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello', 'es' => 'Hola, mundo']]);

    expect($content->get("/api/content/news/{$record}?locale=es", $content->contentToken())->getStatusCode())->toBe(400)
        ->and($content->get("/api/content/news/{$record}?locale=es&preview=true", $content->contentToken())->getStatusCode())->toBe(403)
        ->and(json($content->get("/api/content/news/{$record}?locale=es&preview=true", $content->contentToken(preview: true)), 'data.title'))->toBe('Hola, mundo');
});

it('describes the languages a site can show', function (): void {
    $content = ContentFixture::create();
    $public = $content->get('/api/content');
    $previewToken = $content->contentToken(preview: true);
    $preview = $content->get('/api/content?preview=true', $previewToken);

    expect($public->getStatusCode())->toBe(200)
        ->and(json($public, 'primaryLocale'))->toBe('ca')
        ->and(json($public, 'locales'))->toBe([
            ['code' => 'ca', 'name' => 'Català', 'status' => 'public'],
            ['code' => 'en', 'name' => 'English', 'status' => 'public'],
        ])
        ->and($public->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($public->headers->get('Cache-Control'))->toContain('public')
        ->and(json($preview, 'locales.2'))->toBe(['code' => 'es', 'name' => 'Español', 'status' => 'hidden'])
        ->and($preview->headers->get('Cache-Control'))->toContain('no-store')
        // Hidden languages need both the parameter and a credential, as everywhere else.
        ->and(json($content->get('/api/content', $previewToken), 'locales'))->toHaveCount(2)
        ->and($content->get('/api/content?locale=es', $previewToken)->getStatusCode())->toBe(400)
        ->and($content->get('/api/content?preview=true')->getStatusCode())->toBe(403)
        ->and($content->get('/api/content?preview=true', $content->contentToken())->getStatusCode())->toBe(403)
        ->and($content->get('/api/content', 'crt_wrong')->getStatusCode())->toBe(401)
        ->and($content->get('/api/content//' . Uuid::v7())->getStatusCode())->toBe(404);
});

it('filters and sorts through the value index', function (): void {
    $content = ContentFixture::create();
    $token = $content->contentToken();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $cheap = $content->record($content->newsModel, ['title' => ['ca' => 'B', 'en' => 'B'], 'price' => 9, 'featured' => true, 'tags' => ['red'], 'category' => $tech]);
    $dear = $content->record($content->newsModel, ['title' => ['ca' => 'A', 'en' => 'A'], 'price' => 10, 'tags' => ['red', 'blue']]);
    $free = $content->record($content->newsModel, ['title' => ['ca' => 'C', 'en' => 'C']]);

    $ids = static fn(string $query): array => listedIds($content->get('/api/content/news?' . $query, $token));

    expect($ids('sort=-price'))->toBe([$dear, $cheap, $free])
        ->and($ids('sort=title'))->toBe([$dear, $cheap, $free])
        ->and($ids('filter[price][gte]=10'))->toBe([$dear])
        ->and($ids('filter[price][lt]=10'))->toBe([$cheap])
        ->and($ids('filter[featured]=true'))->toBe([$cheap])
        ->and($ids('filter[tags]=blue'))->toBe([$dear])
        ->and($ids('filter[tags][in]=red,blue&sort=title'))->toBe([$dear, $cheap])
        ->and($ids('filter[price][exists]=false'))->toBe([$free])
        ->and($ids('filter[category]=' . $tech))->toBe([$cheap])
        ->and($ids('filter[tags][ne]=red'))->toBe([$free])
        ->and($ids("filter[id][in]={$free},{$cheap}&sort=title"))->toBe([$cheap, $free])
        ->and($ids('filter[title]=A&locale=ca'))->toBe([$dear]);
});

it('filters by ranges and by text found anywhere in a value', function (): void {
    $content = ContentFixture::create();
    $token = $content->contentToken();
    $cheap = $content->record($content->newsModel, ['title' => ['ca' => 'Escola d’estiu', 'en' => 'Summer school'], 'price' => 9]);
    $dear = $content->record($content->newsModel, ['title' => ['ca' => 'École 100%', 'en' => 'School'], 'price' => 20, 'tags' => ['red', 'blue']]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Fira', 'en' => 'Fair'], 'price' => 30]);

    $ids = static fn(string $query): array => listedIds($content->get('/api/content/news?' . $query, $token));
    $errors = static fn(string $query): mixed => json($content->get('/api/content/news?' . $query, $token), 'errors');

    // Ranges include both ends; text is found without case or accents, and `%` is a character.
    expect($ids('filter[price][between]=9,20&sort=price'))->toBe([$cheap, $dear])
        ->and($ids('filter[price][between]=10,29'))->toBe([$dear])
        ->and($ids('filter[title][contains]=ESCOLA'))->toBe([$cheap])
        ->and($ids('filter[title][contains]=ecole&locale=ca'))->toBe([$dear])
        ->and($ids('filter[title][contains]=school&locale=en&sort=price'))->toBe([$cheap, $dear])
        ->and($ids('filter[title][contains]=0%'))->toBe([$dear])
        ->and($ids('filter[tags][contains]=lu'))->toBe([$dear])
        ->and($errors('filter[price][contains]=1&filter[title][between]=a&filter[tags][between]=a,'))->toBe([
            'filter.price' => 'invalid',
            'filter.title' => 'invalid',
            'filter.tags' => 'invalid',
        ]);
});

it('pages, selects fields, and includes related records', function (): void {
    $content = ContentFixture::create();
    $token = $content->contentToken();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $hidden = $content->record($content->categoryModel, ['name' => 'Hidden'], publish: false);
    $content->record($content->newsModel, ['title' => ['ca' => 'A', 'en' => 'A'], 'category' => $tech]);
    $content->record($content->newsModel, ['title' => ['ca' => 'B', 'en' => 'B'], 'category' => $hidden]);

    $page = $content->get('/api/content/news?sort=title&limit=1&offset=1&fields=title', $token);
    $included = $content->get('/api/content/news?sort=title&include=category', $token);

    expect(json($page, 'meta'))->toBe(['total' => 2, 'limit' => 1, 'offset' => 1])
        ->and(array_keys((array) json($page, 'data.0')))->toBe(['id', 'model', 'title', 'meta'])
        ->and(json($included, 'data.0.category'))->toMatchArray(['id' => $tech, 'name' => 'Tech'])
        ->and(json($included, 'data.1.category'))->toBeNull()
        ->and(json($content->get('/api/content/news?sort=title', $token), 'data.0.category'))->toBe($tech);
});

it('serves one record and the record of a singleton', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $content->record($content->pageModel, ['heading' => ['ca' => 'Benvinguts']]);

    expect(json($content->get("/api/content/category/{$tech}"), 'data.name'))->toBe('Tech')
        ->and($content->get('/api/content/category/019a8b7c-0000-7000-8000-000000000000')->getStatusCode())->toBe(404)
        ->and(json($content->get('/api/content/home'), 'data.heading'))->toBe('Benvinguts')
        ->and(json($content->get('/api/content/home'), 'data.meta.publishedAt'))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/');
});

it('explains invalid queries', function (): void {
    $content = ContentFixture::create();

    $response = $content->get('/api/content/news?filter[price]=cheap&filter[colour]=red&filter[body]=x&sort=body&limit=500&include=title', $content->contentToken());

    expect($response->getStatusCode())->toBe(400)
        ->and(json($response, 'errors'))->toBe([
            'filter.price' => 'invalid',
            'filter.colour' => 'unknown',
            'filter.body' => 'invalid',
            'sort' => 'invalid',
            'limit' => 'invalid',
            'include' => 'invalid',
        ]);
});

it('answers unknown models and CORS preflights', function (): void {
    $content = ContentFixture::create();
    $preflight = request('OPTIONS', '/api/content/news', $content->paths->root);

    expect($content->get('/api/content/missing')->getStatusCode())->toBe(404)
        ->and($preflight->getStatusCode())->toBe(204)
        ->and($preflight->headers->get('Access-Control-Allow-Headers'))->toBe('Authorization');
});

it('sends CORS headers with errors, so browsers can read them', function (): void {
    $content = ContentFixture::create();

    $response = $content->get('/api/content/news?limit=500');

    expect($response->getStatusCode())->toBe(401)
        ->and($response->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($content->get('/api/content/missing')->headers->get('Access-Control-Allow-Origin'))->toBe('*');
});

it('keeps token and preview responses out of shared caches', function (): void {
    $content = ContentFixture::create();
    $response = $content->get('/api/content/news?preview=true', $content->contentToken(preview: true));

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Cache-Control'))->toContain('private')
        ->and($response->headers->get('Vary'))->toBe('Authorization');
});

it('refuses parameters given as lists or left empty', function (): void {
    $content = ContentFixture::create();

    $response = $content->get('/api/content/news?preview[]=true&filter[tags][in]=red,,blue', $content->contentToken());

    expect(json($response, 'errors'))->toBe(['preview' => 'invalid', 'filter.tags' => 'invalid']);
});

it('refuses parameters an endpoint does not take', function (): void {
    $content = ContentFixture::create();
    $tech = $content->record($content->categoryModel, ['name' => 'Tech']);
    $errors = static fn(string $uri): mixed => json($content->get($uri), 'errors');
    $list = ['filter' => 'unknown', 'sort' => 'unknown', 'limit' => 'unknown', 'offset' => 'unknown'];

    expect($errors('/api/content/category?page=2&limit=1'))->toBe(['page' => 'unknown'])
        ->and($errors('/api/content?fields=name'))->toBe(['fields' => 'unknown'])
        ->and($errors('/api/sync?include=category'))->toBe(['include' => 'unknown'])
        ->and($errors("/api/content/category/{$tech}?filter[name]=x&sort=name&limit=1&offset=0"))->toBe($list)
        ->and($errors('/api/content/home?filter[heading]=x&sort=heading&limit=1&offset=0'))->toBe($list)
        ->and($content->get("/api/content/category/{$tech}?locale=en&fields=name&preview=false")->getStatusCode())->toBe(200);
});

it('refuses empty parameters', function (string $name): void {
    $content = ContentFixture::create();

    expect(json($content->get("/api/content/category?{$name}="), 'errors'))->toBe([$name => 'invalid']);
})->with(['limit', 'offset', 'locale', 'sort', 'fields', 'include', 'preview']);

it('reads the dates of filters however they are written, and refuses what is none', function (): void {
    $content = ContentFixture::create();
    $token = $content->contentToken();
    $content->addField($content->newsModel, ['apiKey' => 'starts', 'type' => 'dateTime', 'label' => 'Starts']);
    $content->addField($content->newsModel, ['apiKey' => 'day', 'type' => 'dateTime', 'label' => 'Day', 'settings' => ['includeTime' => false]]);
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'A', 'en' => 'A'], 'starts' => '2026-11-14T09:30:00Z', 'day' => '2026-11-14']);
    $find = static fn(string $field, string $filter): array => listedIds($content->get("/api/content/news?filter[{$field}]" . $filter, $token));
    $error = static fn(string $field, string $value): mixed => json($content->get("/api/content/news?filter[{$field}]=" . urlencode($value), $token), 'errors');

    expect($find('starts', '=2026-11-14T09:30:00.000Z'))->toBe([$id])
        ->and($find('starts', '=' . urlencode('2026-11-14T10:30:00+01:00')))->toBe([$id])
        ->and($find('starts', '[lt]=2026-11-14T09:30:00.000Z'))->toBe([])
        ->and($find('starts', '[between]=2026-11-14,2026-11-15'))->toBe([$id])
        ->and($find('day', '[lte]=2026-11-14'))->toBe([$id])
        ->and($find('starts', '[contains]=2026-11'))->toBe([$id]);

    foreach (['tomorrow', '2026-02-30', '2026-02-30T10:00:00Z', '2026-11-14T25:00:00Z', '2026-11-14T10:00:00'] as $value) {
        expect($error('starts', $value))->toBe(['filter.starts' => 'invalid']);
    }

    // A date is its first moment, also where the field holds no time.
    expect($error('day', 'today'))->toBe(['filter.day' => 'invalid'])
        ->and($find('day', '[lt]=2026-11-14T09:30:00.000Z'))->toBe([$id])
        ->and($find('day', '[gte]=2026-11-14T00:00:00.000Z'))->toBe([$id])
        ->and($find('day', '[gte]=2026-11-14T09:30:00Z'))->toBe([]);
});

it('refuses IDs no record or asset can have', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $response = $content->get('/api/content/news?filter[category]=tech&filter[cover][in]=1,2&filter[id]=' . urlencode("01a1dc34-e3fb-70cd-b937-b5b9d5455d02\n"), $content->contentToken());

    expect(json($response, 'errors'))->toEqualCanonicalizing(['filter.id' => 'invalid', 'filter.category' => 'invalid', 'filter.cover' => 'invalid'])
        // Text to find inside an ID is no ID.
        ->and($content->get('/api/content/news?filter[category][contains]=01a', $content->contentToken())->getStatusCode())->toBe(200);
});

it('dates published content by its published version, never by its draft', function (): void {
    $content = ContentFixture::create();
    $token = $content->contentToken(preview: true);
    $older = $content->record($content->categoryModel, ['name' => 'Older']);
    $newer = $content->record($content->categoryModel, ['name' => 'Newer']);
    $connection = testContainer($content->paths)->connection();
    $connection->execute('UPDATE ' . $connection->table('records') . " SET created_at = '2026-01-01 10:00:00', updated_at = '2026-01-01 10:00:00', published_at = '2026-01-02 10:00:00', first_published_at = '2026-01-02 10:00:00', published_updated_at = '2026-01-02 10:00:00' WHERE id = :id", ['id' => $older]);

    operation($content->paths, $content->session, 'records.update', ['id' => $older, 'version' => versionOf($content->paths, $older), 'values' => ['name' => 'Draft']]);
    $published = $content->get("/api/content/category/{$older}");
    $draft = $content->get("/api/content/category/{$older}?preview=true", $token);

    expect(json($published, 'data.meta'))->toBe(['createdAt' => '2026-01-01T10:00:00Z', 'updatedAt' => '2026-01-02T10:00:00Z', 'publishedAt' => '2026-01-02T10:00:00Z', 'firstPublishedAt' => '2026-01-02T10:00:00Z'])
        ->and(json($draft, 'data.meta.updatedAt'))->not->toBe('2026-01-02T10:00:00Z')
        ->and(listedIds($content->get('/api/content/category?sort=updatedAt')))->toBe([$older, $newer])
        ->and(listedIds($content->get('/api/content/category?sort=-firstPublishedAt')))->toBe([$newer, $older]);

    // A conversion rewrites what sites read without publishing.
    $container = testContainer($content->paths);
    $schema = $container->liveSchema()->load();
    $record = $container->records()->find($older);
    $model = $schema->model($content->categoryModel);
    assert($record !== null && $model !== null);
    $container->records()->rewrite($record, $model, $schema, $record->draft, $record->published);
    $rewritten = $content->get("/api/content/category/{$older}");

    expect(json($rewritten, 'data.meta.updatedAt'))->not->toBe('2026-01-02T10:00:00Z')
        ->and(json($rewritten, 'data.meta.publishedAt'))->toBe('2026-01-02T10:00:00Z');

    operation($content->paths, $content->session, 'records.publish', ['id' => $older]);
    $again = $content->get("/api/content/category/{$older}");

    expect(json($again, 'data.meta.updatedAt'))->toBe(json($again, 'data.meta.publishedAt'))
        ->and(json($again, 'data.meta.updatedAt'))->not->toBe('2026-01-02T10:00:00Z')
        ->and(json($again, 'data.meta.firstPublishedAt'))->toBe('2026-01-02T10:00:00Z');

    $entries = json($content->get('/api/sync'), 'data');
    $synced = array_column(is_array($entries) ? array_column($entries, 'record') : [], 'meta', 'id');

    expect($synced[$older] ?? null)->toBe(json($again, 'data.meta'));
});

it('sends CORS headers when no route or controller answered', function (): void {
    $content = ContentFixture::create();
    $origin = static fn(Response $response): ?string => $response->headers->get('Access-Control-Allow-Origin');
    $missing = $content->get('/api/content/news/not-an-id');
    $method = request('POST', '/api/content/news', $content->paths->root);

    expect([$missing->getStatusCode(), $origin($missing)])->toBe([404, '*'])
        ->and([$method->getStatusCode(), $origin($method)])->toBe([405, '*'])
        ->and($method->headers->get('Allow'))->toContain('GET')
        ->and($origin($content->get('/api/project/nothing')))->toBeNull();

    $connection = testContainer($content->paths)->connection();
    $connection->execute('DROP TABLE ' . $connection->table('records'));
    $log = ini_set('error_log', '/dev/null');

    try {
        $failed = $content->get('/api/content/category');
    } finally {
        ini_set('error_log', (string) $log);
    }

    expect([$failed->getStatusCode(), $origin($failed)])->toBe([500, '*']);
});

it('serves values of the newer types as stored and filters by slug', function (): void {
    $content = ContentFixture::create();
    $category = $content->categoryModel;
    $content->addField($category, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'settings' => ['source' => $content->fields['name']]]);
    $content->addField($category, ['apiKey' => 'color', 'type' => 'color', 'label' => 'Color', 'settings' => ['alpha' => true]]);
    $content->addField($category, ['apiKey' => 'data', 'type' => 'json', 'label' => 'Data']);
    $content->addField($category, ['apiKey' => 'place', 'type' => 'location', 'label' => 'Place']);
    $content->addField($category, ['apiKey' => 'intro', 'type' => 'longText', 'label' => 'Intro', 'settings' => ['format' => 'markdown']]);
    $content->addField($category, ['apiKey' => 'body', 'type' => 'longText', 'label' => 'Body', 'settings' => ['format' => 'html']]);
    $tech = $content->record($category, [
        'name' => 'Tech',
        'slug' => 'tech',
        'color' => '#00FF0080',
        'data' => ['order' => [3, 1, 2]],
        'place' => ['latitude' => 41.3874, 'longitude' => 2.1686],
        'intro' => '# Tech',
        'body' => '<p><strong>Tech</strong> news</p>',
    ]);
    $content->record($category, ['name' => 'Food', 'slug' => 'food']);

    $response = $content->get('/api/content/category?filter[slug]=tech');

    expect(listedIds($response))->toBe([$tech])
        ->and(json($response, 'data.0'))->toMatchArray([
            'slug' => 'tech',
            'color' => '#00ff0080',
            'data' => ['order' => [3, 1, 2]],
            'place' => ['latitude' => 41.3874, 'longitude' => 2.1686],
            'intro' => '# Tech',
            'body' => '<p><strong>Tech</strong> news</p>',
        ])
        ->and(listedIds($content->get('/api/content/category?sort=-slug&fields=slug')))->toHaveCount(2)
        ->and(json($content->get('/api/content/category?sort=slug&fields=slug'), 'data.0.slug'))->toBe('food')
        ->and($content->get('/api/content/category?filter[data]=x')->getStatusCode())->toBe(400);
});
