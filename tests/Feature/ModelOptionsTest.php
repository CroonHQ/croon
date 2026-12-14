<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;
use Croon\Tests\Support\RoleLanguagesPackage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs an operation as the fixture's admin, whatever it answers.
 *
 * @param  array<mixed>  $input
 */
function asAdmin(ContentFixture $content, string $name, array $input = []): Response
{
    return operation($content->paths, $content->session, $name, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
}

/**
 * Changes a model's settings as the fixture's admin.
 *
 * @param  array<mixed>  $settings
 */
function updateModel(ContentFixture $content, string $modelId, array $settings): Response
{
    return asAdmin($content, 'models.update', ['id' => $modelId] + $settings);
}

/**
 * The decoded schema file of a model.
 *
 * @return array<mixed>
 */
function modelFile(ContentFixture $content, string $apiKey): array
{
    $data = json_decode((string) file_get_contents($content->paths->schema("models/{$apiKey}.json")), true);

    return is_array($data) ? $data : [];
}

/**
 * The titles (in Catalan) of the records a list answer holds, in order.
 *
 * @return list<mixed>
 */
function titlesOf(mixed $records): array
{
    $titles = [];

    foreach (is_array($records) ? $records : [] as $record) {
        $draft = is_array($record) && is_array($record['draft'] ?? null) ? $record['draft'] : null;
        $titles[] = $draft === null ? (is_array($record) ? $record['title'] ?? null : null) : (is_array($draft['title'] ?? null) ? $draft['title']['ca'] ?? null : null);
    }

    return $titles;
}

/**
 * Text at a dot path of a JSON response, or an empty text.
 */
function textAt(Response $response, string $path): string
{
    $value = json($response, $path);

    return is_string($value) ? $value : '';
}

it('keeps the new model options in the schema file, in canonical order, and leaves them out when unset', function (): void {
    $content = ContentFixture::create();
    $cover = $content->addField($content->newsModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $title = $content->fields['title'];
    $body = $content->fields['body'];

    $response = updateModel($content, $content->newsModel, [
        'incompleteDrafts' => true,
        'allLocalesRequired' => true,
        'previewImageField' => $cover,
        'defaultOrder' => ['by' => 'title', 'direction' => 'asc'],
        'seoFallbacks' => ['title' => $title, 'description' => $body, 'image' => $cover],
    ]);
    $file = modelFile($content, 'news');

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'model.previewImageField'))->toBe($cover)
        ->and(array_keys($file))->toBe(['id', 'apiKey', 'kind', 'label', 'description', 'publicRead', 'incompleteDrafts', 'allLocalesRequired', 'previewImageField', 'fields', 'defaultOrder', 'seoFallbacks'])
        ->and($file['defaultOrder'])->toBe(['by' => 'title', 'direction' => 'asc'])
        ->and($file['seoFallbacks'])->toBe(['title' => $title, 'description' => $body, 'image' => $cover]);

    $cleared = updateModel($content, $content->newsModel, [
        'incompleteDrafts' => false,
        'allLocalesRequired' => false,
        'previewImageField' => null,
        'defaultOrder' => null,
        'seoFallbacks' => ['title' => null],
    ]);

    expect($cleared->getStatusCode())->toBe(200)
        ->and(array_keys(modelFile($content, 'news')))->toBe(['id', 'apiKey', 'kind', 'label', 'description', 'publicRead', 'fields']);
});

it('validates the new model options', function (): void {
    $content = ContentFixture::create();
    $photos = $content->addField($content->newsModel, ['apiKey' => 'photos', 'type' => 'gallery', 'label' => 'Photos']);
    $markdown = $content->addField($content->newsModel, ['apiKey' => 'notes', 'type' => 'longText', 'label' => 'Notes', 'settings' => ['format' => 'markdown']]);
    $errors = static fn(array $settings, ?string $model = null): mixed => json(updateModel($content, $model ?? $content->newsModel, $settings), 'errors');
    $block = textAt(asAdmin($content, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote']), 'model.id');

    expect($errors(['incompleteDrafts' => 'yes', 'allLocalesRequired' => 1]))->toBe(['incompleteDrafts' => 'invalid', 'allLocalesRequired' => 'invalid'])
        ->and($errors(['previewImageField' => $content->fields['title']]))->toBe(['previewImageField' => 'invalid'])
        ->and($errors(['previewImageField' => 'f_missing00000']))->toBe(['previewImageField' => 'unknown_field'])
        ->and(json(updateModel($content, $content->newsModel, ['previewImageField' => $photos]), 'model.previewImageField'))->toBe($photos)
        ->and($errors(['defaultOrder' => ['by' => $content->fields['body'], 'direction' => 'asc']]))->toBe(['defaultOrder.by' => 'invalid'])
        ->and($errors(['defaultOrder' => ['by' => $content->fields['category'], 'direction' => 'asc']]))->toBe(['defaultOrder.by' => 'invalid'])
        ->and($errors(['defaultOrder' => ['by' => 'f_missing00000', 'direction' => 'up', 'extra' => 1]]))->toBe(['defaultOrder.by' => 'unknown_field', 'defaultOrder.direction' => 'invalid', 'defaultOrder.extra' => 'unknown'])
        ->and($errors(['defaultOrder' => ['direction' => 'asc']]))->toBe(['defaultOrder.by' => 'required'])
        ->and($errors(['defaultOrder' => ['by' => 'updatedAt', 'direction' => 'asc']], $content->pageModel))->toBe(['defaultOrder' => 'invalid'])
        ->and($errors(['seoFallbacks' => ['title' => $content->fields['body'], 'description' => $markdown, 'image' => $content->fields['title'], 'card' => null]]))->toBe([
            'seoFallbacks.title' => 'invalid',
            'seoFallbacks.description' => 'invalid',
            'seoFallbacks.image' => 'invalid',
            'seoFallbacks.card' => 'unknown',
        ])
        ->and($errors(['seoFallbacks' => ['title' => 'f_missing00000']]))->toBe(['seoFallbacks.title' => 'unknown_field'])
        ->and($errors(['incompleteDrafts' => true, 'allLocalesRequired' => true], $block))->toBe(['incompleteDrafts' => 'invalid', 'allLocalesRequired' => 'invalid'])
        ->and($errors(['seoFallbacks' => ['title' => null]], $block))->toBe(['seoFallbacks' => 'invalid'])
        // New records of a model that needs every language start with all of them.
        ->and($errors(['allLocalesRequired' => true, 'newRecordLocales' => 'primary']))->toBe(['newRecordLocales' => 'invalid'])
        ->and(json(asAdmin($content, 'models.create', ['apiKey' => 'event', 'kind' => 'collection', 'label' => 'Events', 'allLocalesRequired' => true, 'incompleteDrafts' => true]), 'model.allLocalesRequired'))->toBeTrue()
        ->and(json(asAdmin($content, 'models.create', ['apiKey' => 'other', 'kind' => 'collection', 'label' => 'Other', 'previewImageField' => $photos]), 'errors'))->toBe(['previewImageField' => 'unknown_field'])
        ->and(json(asAdmin($content, 'models.create', ['apiKey' => 'sorted', 'kind' => 'collection', 'label' => 'Sorted', 'defaultOrder' => ['by' => 'title', 'direction' => 'asc']]), 'model.defaultOrder'))->toBe(['by' => 'title', 'direction' => 'asc']);
});

it('clears the options that name a field when it is deleted', function (): void {
    $content = ContentFixture::create();
    $cover = $content->addField($content->newsModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    updateModel($content, $content->newsModel, [
        'previewImageField' => $cover,
        'defaultOrder' => ['by' => $content->fields['price'], 'direction' => 'desc'],
        'seoFallbacks' => ['description' => $content->fields['body'], 'image' => $cover],
    ]);

    asAdmin($content, 'fields.delete', ['modelId' => $content->newsModel, 'id' => $cover]);
    asAdmin($content, 'fields.delete', ['modelId' => $content->newsModel, 'id' => $content->fields['price']]);
    $news = modelFile($content, 'news');

    expect($news)->not->toHaveKey('previewImageField')
        ->and($news)->not->toHaveKey('defaultOrder')
        ->and($news['seoFallbacks'] ?? null)->toBe(['title' => null, 'description' => $content->fields['body'], 'image' => null]);

    asAdmin($content, 'fields.delete', ['modelId' => $content->newsModel, 'id' => $content->fields['body']]);

    expect(modelFile($content, 'news'))->not->toHaveKey('seoFallbacks');
});

it('lists records in the model\'s default order, for editors and for sites', function (): void {
    $content = ContentFixture::create();
    $content->record($content->newsModel, ['title' => ['ca' => 'Bravo', 'en' => 'Bravo'], 'price' => 30]);
    $content->record($content->newsModel, ['title' => ['ca' => 'alfa', 'en' => 'alfa'], 'price' => 10]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Charlie', 'en' => 'Charlie'], 'price' => 20]);
    asAdmin($content, 'models.update', ['id' => $content->newsModel, 'publicRead' => true]);
    $editors = static fn(): array => titlesOf(json(asAdmin($content, 'records.list', ['modelId' => $content->newsModel]), 'records'));
    $site = static fn(string $query = ''): array => titlesOf(json($content->get('/api/content/news?' . $query), 'data'));
    // Without a default order, sites keep getting the newest records first.
    $before = $site();

    updateModel($content, $content->newsModel, ['defaultOrder' => ['by' => $content->fields['price'], 'direction' => 'asc']]);

    expect($before)->toBe(['Charlie', 'alfa', 'Bravo'])
        ->and($editors())->toBe(['alfa', 'Charlie', 'Bravo'])
        ->and($site())->toBe(['alfa', 'Charlie', 'Bravo'])
        // A sort the request asks for wins.
        ->and($site('sort=-price'))->toBe(['Bravo', 'Charlie', 'alfa']);

    updateModel($content, $content->newsModel, ['defaultOrder' => ['by' => 'title', 'direction' => 'asc']]);

    expect($editors())->toBe(['alfa', 'Bravo', 'Charlie'])
        ->and($site())->toBe(['alfa', 'Bravo', 'Charlie']);

    updateModel($content, $content->newsModel, ['defaultOrder' => ['by' => 'updatedAt', 'direction' => 'asc']]);

    expect(json(asAdmin($content, 'records.list', ['modelId' => $content->newsModel]), 'total'))->toBe(3)
        ->and(count($editors()))->toBe(3);
});

it('orders text without case or accents, in default orders and in explicit sorts', function (): void {
    $content = ContentFixture::create();
    asAdmin($content, 'models.update', ['id' => $content->newsModel, 'publicRead' => true]);

    foreach (['zeta', 'Èxit', 'Bravo', 'alfa'] as $title) {
        $content->record($content->newsModel, ['title' => ['ca' => $title, 'en' => $title]]);
    }

    $expected = ['alfa', 'Bravo', 'Èxit', 'zeta'];
    $site = static fn(string $query = ''): array => titlesOf(json($content->get('/api/content/news?' . $query), 'data'));

    expect($site('sort=title'))->toBe($expected)
        ->and($site('sort=-title'))->toBe(array_reverse($expected));

    updateModel($content, $content->newsModel, ['defaultOrder' => ['by' => 'title', 'direction' => 'asc']]);

    expect(titlesOf(json(asAdmin($content, 'records.list', ['modelId' => $content->newsModel]), 'records')))->toBe($expected)
        ->and($site())->toBe($expected);
});

it('lists records without a value in the default order last, in both directions', function (): void {
    $content = ContentFixture::create();
    asAdmin($content, 'models.update', ['id' => $content->newsModel, 'publicRead' => true]);
    $kicker = $content->addField($content->newsModel, ['apiKey' => 'kicker', 'type' => 'text', 'label' => 'Kicker', 'localized' => true]);

    foreach (['A' => 'beta', 'B' => null, 'C' => 'alfa'] as $title => $value) {
        $content->record($content->newsModel, ['title' => ['ca' => $title, 'en' => $title], 'kicker' => $value === null ? ['en' => 'only English'] : ['ca' => $value]]);
    }

    $editors = static fn(): array => titlesOf(json(asAdmin($content, 'records.list', ['modelId' => $content->newsModel]), 'records'));
    $site = static fn(): array => titlesOf(json($content->get('/api/content/news'), 'data'));

    foreach (['asc' => ['C', 'A', 'B'], 'desc' => ['A', 'C', 'B']] as $direction => $expected) {
        updateModel($content, $content->newsModel, ['defaultOrder' => ['by' => $kicker, 'direction' => $direction]]);

        expect($editors())->toBe($expected)
            ->and($site())->toBe($expected);
    }

    // An explicit sort keeps records without a value first in ascending order.
    expect(titlesOf(json($content->get('/api/content/news?sort=kicker'), 'data')))->toBe(['B', 'C', 'A']);
});

it('sends the preview image of each listed record, the first image of the field', function (): void {
    $content = ContentFixture::create();
    $photos = $content->addField($content->newsModel, ['apiKey' => 'photos', 'type' => 'gallery', 'label' => 'Photos', 'settings' => ['kinds' => ['image', 'document']]]);
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg(400, 300));
    $guide = MediaFiles::asset($content->paths, $content->session, 'guide.pdf', "%PDF-1.4\n%%EOF\n");
    $withPhoto = $content->record($content->newsModel, ['title' => ['ca' => 'Amb foto'], 'photos' => [$guide, $photo]], publish: false);
    $without = $content->record($content->newsModel, ['title' => ['ca' => 'Sense foto']], publish: false);

    $plain = asAdmin($content, 'records.list', ['modelId' => $content->newsModel]);
    updateModel($content, $content->newsModel, ['previewImageField' => $photos]);
    $previews = json(asAdmin($content, 'records.list', ['modelId' => $content->newsModel]), 'previews');

    expect(body($plain))->not->toHaveKey('previews')
        ->and(is_array($previews) ? array_keys($previews) : null)->toEqualCanonicalizing([$withPhoto, $without])
        ->and(is_array($previews) && is_array($previews[$withPhoto]) ? $previews[$withPhoto]['id'] : null)->toBe($photo)
        ->and(is_array($previews) ? $previews[$without] : false)->toBeNull();
});

it('falls back to the model\'s SEO fields before the project\'s defaults, per language, never to an SVG', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'seo', 'type' => 'seo', 'label' => 'SEO', 'localized' => true]);
    $summary = $content->addField($content->newsModel, ['apiKey' => 'summary', 'type' => 'longText', 'label' => 'Summary', 'localized' => true]);
    $photos = $content->addField($content->newsModel, ['apiKey' => 'photos', 'type' => 'gallery', 'label' => 'Photos']);
    $icon = MediaFiles::asset($content->paths, $content->session, 'icon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>');
    $photo = MediaFiles::asset($content->paths, $content->session, 'photo.jpg', MediaFiles::jpeg(1200, 630));
    $default = MediaFiles::asset($content->paths, $content->session, 'share.jpg', MediaFiles::jpeg(1200, 630));
    asAdmin($content, 'seo.defaults.update', ['locales' => ['ca' => ['siteName' => 'Northwind', 'titleSuffix' => ' · Northwind', 'description' => 'El cafè del barri', 'image' => $default]]]);
    updateModel($content, $content->newsModel, ['seoFallbacks' => ['title' => $content->fields['title'], 'description' => $summary, 'image' => $photos]]);
    $news = $content->record($content->newsModel, [
        'title' => ['ca' => 'Hola', 'en' => 'Hello'],
        'summary' => ['ca' => "Primera línia\nsegona línia"],
        'photos' => [$icon, $photo],
        'seo' => ['en' => ['title' => 'Hello, world']],
    ]);
    $bare = $content->record($content->newsModel, ['title' => ['ca' => 'Buit', 'en' => 'Empty']]);
    $token = $content->contentToken();
    $meta = static function (string $id, string $locale) use ($content, $token): array {
        $meta = json($content->get("/api/content/news/{$id}?locale={$locale}", $token), 'data.seo.meta');

        return is_array($meta) ? $meta : [];
    };
    $catalan = $meta($news, 'ca');
    $english = $meta($news, 'en');
    $empty = $meta($bare, 'ca');

    expect($catalan['title'])->toBe('Hola · Northwind')
        ->and($catalan['description'])->toBe('Primera línia segona línia')
        ->and(is_array($catalan['image']) ? $catalan['image']['id'] : null)->toBe($photo)
        // The record's own SEO value comes first; empty parts take the fallbacks.
        ->and($english['title'])->toBe('Hello, world · Northwind')
        // The summary has no English value: it falls back to Catalan, as values do.
        ->and($english['description'])->toBe('Primera línia segona línia')
        ->and($empty['description'])->toBe('El cafè del barri')
        ->and(is_array($empty['image']) ? $empty['image']['id'] : null)->toBe($default);

    $onlySvg = $content->record($content->newsModel, ['title' => ['ca' => 'Icona', 'en' => 'Icon'], 'photos' => [$icon]]);

    $image = $meta($onlySvg, 'ca')['image'] ?? null;

    expect(is_array($image) ? $image['id'] : null)->toBe($default);
});

it('saves incomplete drafts of models that allow them, and refuses to publish them until they are complete', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'kicker', 'type' => 'text', 'label' => 'Kicker', 'validations' => ['length' => ['min' => 5, 'max' => 10]]]);
    $create = static fn(array $values, bool $publish = false): Response => asAdmin($content, 'records.create', ['modelId' => $content->newsModel, 'values' => $values, 'publish' => $publish]);

    expect(json($create(['kicker' => 'Hi']), 'errors'))->toBe(['kicker' => 'too_short']);

    updateModel($content, $content->newsModel, ['incompleteDrafts' => true]);
    $draft = $create(['kicker' => 'Hi']);
    $id = textAt($draft, 'record.id');

    expect($draft->getStatusCode())->toBe(200)
        ->and(json($draft, 'incomplete'))->toBe(['title.ca' => 'required', 'title.en' => 'required', 'kicker' => 'too_short'])
        // Maximums and formats still apply, so stored data is never malformed.
        ->and(json($create(['kicker' => 'Far too long a kicker']), 'errors'))->toBe(['kicker' => 'too_long'])
        ->and(json($create(['price' => 'cheap']), 'errors'))->toBe(['price' => 'invalid'])
        ->and(json(asAdmin($content, 'records.publish', ['id' => $id]), 'errors'))->toBe(['title.ca' => 'required', 'title.en' => 'required', 'kicker' => 'too_short'])
        // A save that publishes too is checked in full.
        ->and(json($create(['title' => ['ca' => 'Hola', 'en' => 'Hi'], 'kicker' => 'Hi'], publish: true), 'errors'))->toBe(['kicker' => 'too_short']);

    $complete = asAdmin($content, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['title' => ['ca' => 'Hola', 'en' => 'Hi'], 'kicker' => 'Hello']]);

    expect(body($complete))->not->toHaveKey('incomplete')
        ->and(json(asAdmin($content, 'records.publish', ['id' => $id]), 'record.status'))->toBe('published');
});

it('lets blocks of an incomplete draft hold fewer blocks than the field asks for until publishing', function (): void {
    $content = ContentFixture::create();
    $quote = textAt(asAdmin($content, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote']), 'model.id');
    $content->addField($quote, ['apiKey' => 'text', 'type' => 'text', 'label' => 'Text', 'validations' => ['length' => ['min' => 4]]]);
    $content->addField($content->newsModel, ['apiKey' => 'sections', 'type' => 'blocks', 'label' => 'Sections', 'settings' => ['models' => [$quote], 'min' => 2]]);
    updateModel($content, $content->newsModel, ['incompleteDrafts' => true]);
    $draft = asAdmin($content, 'records.create', ['modelId' => $content->newsModel, 'values' => [
        'title' => ['ca' => 'Hola', 'en' => 'Hi'],
        'sections' => [['type' => $quote, 'values' => ['text' => 'Hm']]],
    ]]);

    expect($draft->getStatusCode())->toBe(200)
        ->and(json($draft, 'incomplete'))->toBe(['sections' => 'too_few', 'sections.0.text' => 'too_short'])
        ->and(json(asAdmin($content, 'records.publish', ['id' => json($draft, 'record.id')]), 'errors'))->toBe(['sections' => 'too_few', 'sections.0.text' => 'too_short']);
});

it('saves records of a model that needs every language without one, and refuses to publish them', function (): void {
    $content = ContentFixture::create();
    // Written before the option was on: only in Catalan.
    $catalan = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false, locales: ['ca']);
    updateModel($content, $content->newsModel, ['allLocalesRequired' => true]);
    $create = static fn(array $input): Response => asAdmin($content, 'records.create', ['modelId' => $content->newsModel] + $input);
    $partial = $create(['values' => ['title' => ['ca' => 'Hola']], 'locales' => ['ca']]);

    // Saving is allowed, and says what publishing still needs.
    expect($partial->getStatusCode())->toBe(200)
        ->and(json($partial, 'incomplete'))->toBe(['locales.en' => 'required'])
        // New records start with every language; Spanish is hidden, so it is not asked for.
        ->and(json($create(['values' => ['title' => ['ca' => 'Hola', 'en' => 'Hi']]]), 'record.locales'))->toBeNull()
        // Turning the option on rewrites nothing.
        ->and(json(asAdmin($content, 'records.get', ['id' => $catalan]), 'record.locales'))->toBe(['ca'])
        ->and(json(asAdmin($content, 'records.update', ['id' => $catalan, 'version' => versionOf($content->paths, $catalan), 'values' => ['price' => 3]]), 'record.draft.price'))->toBe(3)
        ->and(json(asAdmin($content, 'records.publish', ['id' => $catalan]), 'errors'))->toBe(['locales.en' => 'required']);

    // A save that publishes too keeps the draft and says why it is not published.
    $atOnce = asAdmin($content, 'records.update', ['id' => $catalan, 'version' => versionOf($content->paths, $catalan), 'values' => ['price' => 4], 'publish' => true]);

    expect(json($atOnce, 'publishErrors'))->toBe(['locales.en' => 'required'])
        ->and(json($atOnce, 'record.status'))->toBe('draft');

    asAdmin($content, 'records.addLocale', ['id' => $catalan, 'version' => versionOf($content->paths, $catalan), 'locale' => 'en', 'copyFrom' => 'ca']);

    expect(json(asAdmin($content, 'records.publish', ['id' => $catalan]), 'record.status'))->toBe('published')
        // Removing a public language is a draft change like any other; publishing checks it.
        ->and(json(asAdmin($content, 'records.removeLocale', ['id' => $catalan, 'version' => versionOf($content->paths, $catalan), 'locale' => 'en']), 'record.locales'))->toBe(['ca'])
        ->and(json(asAdmin($content, 'records.publish', ['id' => $catalan]), 'errors'))->toBe(['locales.en' => 'required']);
});

it('lets a translator limited to one language save it in a model that needs every language', function (): void {
    $content = ContentFixture::create();
    // Limiting a role's languages needs a check of them, which Pro registers.
    testPackages([new RoleLanguagesPackage()]);
    updateModel($content, $content->newsModel, ['allLocalesRequired' => true]);
    $record = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false, locales: ['ca']);
    $role = textAt(asAdmin($content, 'roles.create', [
        'name' => 'Catalan translator',
        'permissions' => ['content.manage'],
        'scope' => ['models' => [['modelId' => $content->newsModel, 'actions' => ['read', 'edit']]], 'locales' => ['ca']],
    ]), 'role.id');
    createUser($content->paths, $role, 'nuria@example.com');
    $translator = signIn($content->paths, 'nuria@example.com');

    $saved = operation($content->paths, $translator, 'records.update', ['id' => $record, 'version' => versionOf($content->paths, $record), 'values' => ['title' => ['ca' => 'Bon dia']]]);

    expect($saved->getStatusCode())->toBe(200)
        ->and(json($saved, 'incomplete'))->toBe(['locales.en' => 'required']);
});
