<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\LockedFieldPackage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs an operation as the fixture's admin.
 *
 * @param  array<mixed>  $input
 */
function adminCall(ContentFixture $content, string $name, array $input = []): Response
{
    return operation($content->paths, $content->session, $name, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
}

/**
 * IDs of the records a Content API list answers with, sorted, since records
 * created in the same second tie on every date.
 *
 * @return list<mixed>
 */
function siteIds(ContentFixture $content, string $query, string $token): array
{
    $data = json($content->get('/api/content/news?' . $query, $token), 'data');
    $ids = is_array($data) ? array_column($data, 'id') : [];
    sort($ids);

    return $ids;
}

/**
 * @param  list<string>  $ids
 * @return list<string>
 */
function sortedIds(array $ids): array
{
    sort($ids);

    return $ids;
}

/**
 * Runs a translation change of a field to the end.
 *
 * @param  array<string, mixed>  $options
 */
function changeTranslation(ContentFixture $content, string $modelId, string $fieldId, bool $localized, array $options = []): Response
{
    $job = json(adminCall($content, 'fields.convert', ['modelId' => $modelId, 'id' => $fieldId, 'localized' => $localized] + $options), 'job.id');
    $run = static function () use ($content, $job): Response {
        do {
            $response = adminCall($content, 'jobs.run', ['id' => $job]);
        } while (in_array(json($response, 'job.state'), ['checking', 'converting'], true) && json($response, 'job.error') === null);

        return $response;
    };
    $run();
    adminCall($content, 'jobs.confirm', ['id' => $job]);

    return $run();
}

it('creates records in every language, or in the languages given', function (): void {
    $content = ContentFixture::create();
    $create = static fn(array $input): Response => adminCall($content, 'records.create', ['modelId' => $content->newsModel] + $input);
    $content->addField($content->newsModel, ['apiKey' => 'kicker', 'type' => 'text', 'label' => 'Kicker', 'localized' => true, 'default' => 'Breaking']);

    $every = $create(['values' => ['title' => ['ca' => 'Hola']]]);
    $some = $create(['values' => ['title' => ['en' => 'Hello']], 'locales' => ['es', 'en']]);

    expect(json($every, 'record.locales'))->toBeNull()
        ->and(json($every, 'record.draft.kicker'))->toBe(['ca' => 'Breaking'])
        // In the project's order; defaults go to the record's first language.
        ->and(json($some, 'record.locales'))->toBe(['en', 'es'])
        ->and(json($some, 'record.draft'))->toBe(['title' => ['en' => 'Hello'], 'featured' => false, 'kicker' => ['en' => 'Breaking']])
        ->and(json($create(['locales' => null]), 'record.locales'))->toBeNull()
        ->and(json($create(['values' => ['title' => ['ca' => 'Hola']], 'locales' => ['en']]), 'errors'))->toBe(['title.ca' => 'unknown_locale'])
        ->and(json($create(['locales' => ['fr']]), 'errors'))->toBe(['locales' => 'unknown_locale'])
        ->and(json($create(['locales' => []]), 'errors'))->toBe(['locales' => 'invalid'])
        ->and(json($create(['locales' => ['en', 'en']]), 'errors'))->toBe(['locales' => 'invalid'])
        ->and(json($create(['locales' => 'en']), 'errors'))->toBe(['locales' => 'invalid']);
});

it('starts new records in the primary language when the model says so', function (): void {
    $content = ContentFixture::create();
    $settings = static fn(string $modelId, mixed $value): Response => adminCall($content, 'models.update', ['id' => $modelId, 'newRecordLocales' => $value]);
    $file = static fn(): mixed => json_decode((string) file_get_contents($content->paths->schema('models/news.json')), true);

    $updated = $settings($content->newsModel, 'primary');
    $created = adminCall($content, 'records.create', ['modelId' => $content->newsModel, 'values' => []]);
    $chosen = adminCall($content, 'records.create', ['modelId' => $content->newsModel, 'values' => [], 'locales' => null]);
    $settings($content->pageModel, 'primary');
    $singleton = adminCall($content, 'records.create', ['modelId' => $content->pageModel, 'values' => []]);

    expect(json($updated, 'model.newRecordLocales'))->toBe('primary')
        ->and($file())->toMatchArray(['publicRead' => false, 'newRecordLocales' => 'primary'])
        ->and(json($created, 'record.locales'))->toBe(['ca'])
        ->and(json($chosen, 'record.locales'))->toBeNull()
        ->and(json($singleton, 'record.locales'))->toBe(['ca'])
        ->and(json($settings($content->newsModel, 'some'), 'errors'))->toBe(['newRecordLocales' => 'invalid']);

    $settings($content->newsModel, 'all');
    $block = adminCall($content, 'models.create', ['apiKey' => 'hero', 'kind' => 'block', 'label' => 'Hero', 'newRecordLocales' => 'all']);

    // Blocks have no records of their own, so no languages to start with.
    expect(json($block, 'errors'))->toBe(['newRecordLocales' => 'invalid'])
        ->and($file())->not->toHaveKey('newRecordLocales')
        ->and(json(adminCall($content, 'records.create', ['modelId' => $content->newsModel, 'values' => []]), 'record.locales'))->toBeNull();
});

it('keeps publish on save in the model file only when on, and never for blocks', function (): void {
    $content = ContentFixture::create();
    $update = static fn(mixed $value): Response => operation($content->paths, $content->session, 'models.update', ['id' => $content->pageModel, 'publishOnSave' => $value]);
    $file = static fn(): mixed => json_decode((string) file_get_contents($content->paths->schema('models/home.json')), true);

    expect(json($update(true), 'model.publishOnSave'))->toBeTrue()
        ->and($file())->toMatchArray(['publishOnSave' => true])
        ->and(json($update('yes'), 'errors'))->toBe(['publishOnSave' => 'invalid'])
        ->and(json($update(false), 'model'))->not->toHaveKey('publishOnSave')
        ->and($file())->not->toHaveKey('publishOnSave')
        ->and(json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'hero', 'kind' => 'block', 'label' => 'Hero', 'publishOnSave' => true]), 'errors'))
        ->toBe(['publishOnSave' => 'invalid']);
});

it('adds a language to a record, copying another one or empty', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola'], 'price' => 3], publish: false, locales: ['ca']);
    $add = static fn(array $input): Response => adminCall($content, 'records.addLocale', ['id' => $id, 'version' => versionOf($content->paths, $id)] + $input);

    $copied = $add(['locale' => 'es', 'copyFrom' => 'ca']);
    $empty = $add(['locale' => 'en']);

    expect(json($copied, 'record.locales'))->toBe(['ca', 'es'])
        ->and(json($copied, 'record.draft'))->toBe(['title' => ['ca' => 'Hola', 'es' => 'Hola'], 'price' => 3, 'featured' => false])
        // The list stays explicit once it holds every language.
        ->and(json($empty, 'record.locales'))->toBe(['ca', 'en', 'es'])
        ->and(json($empty, 'record.draft.title'))->toBe(['ca' => 'Hola', 'es' => 'Hola'])
        ->and(json($add(['locale' => 'en']), 'errors'))->toBe(['locale' => 'duplicate'])
        ->and(json($add(['locale' => 'fr']), 'errors'))->toBe(['locale' => 'unknown_locale'])
        ->and(json($add(['locale' => 'EN']), 'errors'))->toBe(['locale' => 'invalid'])
        ->and(json($add([]), 'errors'))->toBe(['locale' => 'required']);

    adminCall($content, 'locales.update', ['locales' => [
        ['code' => 'ca', 'name' => 'Català', 'status' => 'public'],
        ['code' => 'en', 'name' => 'English', 'status' => 'public'],
        ['code' => 'es', 'name' => 'Español', 'status' => 'hidden'],
        ['code' => 'fr', 'name' => 'Français', 'status' => 'public'],
    ]]);
    $other = $content->record($content->newsModel, ['title' => ['ca' => 'Adéu']], publish: false, locales: ['ca']);

    expect(json(adminCall($content, 'records.get', ['id' => $id]), 'record.locales'))->toBe(['ca', 'en', 'es'])
        ->and(json(adminCall($content, 'records.addLocale', ['id' => $other, 'version' => versionOf($content->paths, $other), 'locale' => 'fr', 'copyFrom' => 'en']), 'errors'))->toBe(['copyFrom' => 'unknown_locale']);
});

it('asks the record write rules about the values it copies into a language', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false, locales: ['ca']);
    testPackages([new LockedFieldPackage('title')]);

    expect(json(adminCall($content, 'records.addLocale', ['id' => $id, 'version' => versionOf($content->paths, $id), 'locale' => 'es', 'copyFrom' => 'ca']), 'errors'))->toBe(['title.es' => 'forbidden'])
        ->and(json(adminCall($content, 'records.addLocale', ['id' => $id, 'version' => versionOf($content->paths, $id), 'locale' => 'es']), 'record.locales'))->toBe(['ca', 'es']);
});

it('checks copied values of unique fields against other records', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'code', 'type' => 'text', 'label' => 'Code', 'localized' => true, 'validations' => ['unique' => true]]);
    $content->record($content->newsModel, ['title' => ['ca' => 'A'], 'code' => ['ca' => 'a', 'es' => 'b']], publish: false, locales: ['ca', 'es']);
    $other = $content->record($content->newsModel, ['title' => ['ca' => 'B'], 'code' => ['ca' => 'b']], publish: false, locales: ['ca']);

    $clash = adminCall($content, 'records.addLocale', ['id' => $other, 'version' => versionOf($content->paths, $other), 'locale' => 'es', 'copyFrom' => 'ca']);

    expect($clash->getStatusCode())->toBe(422)
        ->and(json($clash, 'errors'))->toBe(['code.es' => 'not_unique'])
        ->and(json(adminCall($content, 'records.get', ['id' => $other]), 'record.locales'))->toBe(['ca']);
});

it('removes a language and its values from a record, keeping at least one', function (): void {
    $content = ContentFixture::create();
    $token = $content->contentToken();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $remove = static fn(string $locale): Response => adminCall($content, 'records.removeLocale', ['id' => $id, 'version' => versionOf($content->paths, $id), 'locale' => $locale]);

    $withoutSpanish = $remove('es');

    // Only the languages changed: the record has changes to publish.
    expect(json($withoutSpanish, 'record.locales'))->toBe(['ca', 'en'])
        ->and(json($withoutSpanish, 'record.status'))->toBe('changed')
        ->and(json(adminCall($content, 'dashboard.get'), 'models.2.records.changed'))->toBe(1);

    $withoutEnglish = $remove('en');

    expect(json($withoutEnglish, 'record.locales'))->toBe(['ca'])
        ->and(json($withoutEnglish, 'record.draft.title'))->toBe(['ca' => 'Hola'])
        ->and(json($withoutEnglish, 'record.published.title'))->toBe(['ca' => 'Hola', 'en' => 'Hello'])
        ->and(json($withoutEnglish, 'record.publishedLocales'))->toBeNull()
        ->and(json($remove('en'), 'errors'))->toBe(['locale' => 'unknown_locale'])
        ->and(json($remove('ca'), 'errors'))->toBe(['locale' => 'last_locale'])
        // Sites keep the published version until the record is published again.
        ->and(json($content->get("/api/content/news/{$id}?locale=en", $token), 'data.title'))->toBe('Hello');

    adminCall($content, 'records.publish', ['id' => $id]);

    expect($content->get("/api/content/news/{$id}?locale=en", $token)->getStatusCode())->toBe(404)
        ->and(json(adminCall($content, 'records.get', ['id' => $id]), 'record.publishedLocales'))->toBe(['ca']);
});

it('publishes with required values in the public languages of the record', function (): void {
    $content = ContentFixture::create();
    $catalan = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false, locales: ['ca']);
    // Spanish is hidden: being prepared, it may stay empty.
    $english = $content->record($content->newsModel, ['title' => ['en' => 'Hello']], publish: false, locales: ['en', 'es']);
    $both = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false, locales: ['ca', 'en']);
    $publish = static fn(string $id): Response => adminCall($content, 'records.publish', ['id' => $id]);

    expect(json($publish($catalan), 'record.status'))->toBe('published')
        ->and(json($publish($english), 'record.status'))->toBe('published')
        ->and(json($publish($both), 'errors'))->toBe(['title.en' => 'required']);
});

it('serves a record only in its languages', function (): void {
    $content = ContentFixture::create();
    $content->localeStatuses(['es' => 'public']);
    $token = $content->contentToken();
    $content->addField($content->newsModel, ['apiKey' => 'summary', 'type' => 'text', 'label' => 'Summary', 'localized' => true]);
    $every = $content->record($content->newsModel, ['title' => ['ca' => 'Tots', 'en' => 'All', 'es' => 'Todos'], 'summary' => ['ca' => 'Resum']]);
    $catalan = $content->record($content->newsModel, ['title' => ['ca' => 'Català']], locales: ['ca']);
    $foreign = $content->record($content->newsModel, ['title' => ['en' => 'Foreign', 'es' => 'Extranjero'], 'summary' => ['en' => 'Summary']], locales: ['en', 'es']);
    $get = static fn(string $id, string $locale): Response => $content->get("/api/content/news/{$id}?locale={$locale}", $token);

    expect(siteIds($content, 'locale=ca', $token))->toBe(sortedIds([$every, $catalan]))
        ->and(siteIds($content, 'locale=en', $token))->toBe(sortedIds([$every, $foreign]))
        ->and(json($content->get('/api/content/news?locale=en', $token), 'meta.total'))->toBe(2)
        ->and($get($catalan, 'en')->getStatusCode())->toBe(404)
        ->and($content->get("/api/content/news/{$foreign}", $token)->getStatusCode())->toBe(404)
        ->and(json($get($foreign, 'en'), 'data.title'))->toBe('Foreign')
        // The primary language is the fallback only of records written in it.
        ->and(json($get($every, 'en'), 'data.summary'))->toBe('Resum')
        ->and(json($get($foreign, 'es'), 'data.summary'))->toBeNull();
});

it('keeps hidden languages of a record for previews', function (): void {
    $content = ContentFixture::create();
    $preview = $content->contentToken(preview: true);
    $spanish = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'es' => 'Hola, mundo']], locales: ['ca', 'es']);
    $catalan = $content->record($content->newsModel, ['title' => ['ca' => 'Només']], locales: ['ca']);
    $draft = $content->record($content->newsModel, ['title' => ['es' => 'Borrador']], publish: false, locales: ['es']);

    expect(siteIds($content, 'locale=es&preview=true', $preview))->toBe(sortedIds([$spanish, $draft]))
        ->and(siteIds($content, 'locale=ca&preview=true', $preview))->toBe(sortedIds([$spanish, $catalan]))
        ->and(siteIds($content, 'locale=ca', $preview))->toBe(sortedIds([$spanish, $catalan]));
});

it('includes related records only when they are in the language asked for', function (): void {
    $content = ContentFixture::create();
    $token = $content->contentToken();
    $content->addField($content->newsModel, ['apiKey' => 'related', 'type' => 'relations', 'label' => 'Related', 'settings' => ['models' => [$content->categoryModel]]]);
    $catalanCategory = $content->record($content->categoryModel, ['name' => 'Catalana'], locales: ['ca']);
    $everyCategory = $content->record($content->categoryModel, ['name' => 'Totes']);
    $news = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'category' => $catalanCategory, 'related' => [$catalanCategory, $everyCategory]]);
    $included = static fn(string $locale): Response => $content->get("/api/content/news/{$news}?locale={$locale}&include=category,related", $token);

    expect(json($included('ca'), 'data.category.id'))->toBe($catalanCategory)
        ->and(array_column((array) json($included('ca'), 'data.related'), 'id'))->toBe([$catalanCategory, $everyCategory])
        ->and(json($included('en'), 'data.category'))->toBeNull()
        ->and(array_column((array) json($included('en'), 'data.related'), 'id'))->toBe([$everyCategory])
        // Without include, the stored IDs stay as they are.
        ->and(json($content->get("/api/content/news/{$news}?locale=en", $token), 'data.category'))->toBe($catalanCategory)
        ->and(json($content->get('/api/content/category?locale=en'), 'meta.total'))->toBe(1);
});

it('filters and sorts only the records in the language asked for', function (): void {
    $content = ContentFixture::create();
    $token = $content->contentToken();
    $every = $content->record($content->newsModel, ['title' => ['ca' => 'B', 'en' => 'B'], 'price' => 5, 'tags' => ['red']]);
    $catalan = $content->record($content->newsModel, ['title' => ['ca' => 'A']], locales: ['ca']);
    $english = $content->record($content->newsModel, ['title' => ['en' => 'C']], locales: ['en']);
    $ordered = static fn(string $query): array => array_column((array) json($content->get('/api/content/news?' . $query, $token), 'data'), 'id');

    expect(siteIds($content, 'locale=en&filter[price][exists]=false', $token))->toBe([$english])
        ->and(siteIds($content, 'locale=ca&filter[price][exists]=false', $token))->toBe([$catalan])
        ->and(siteIds($content, 'locale=en&filter[tags][ne]=red', $token))->toBe([$english])
        ->and(siteIds($content, 'locale=ca&filter[title][in]=A,C', $token))->toBe([$catalan])
        ->and($ordered('locale=en&sort=-title'))->toBe([$english, $every])
        ->and($ordered('locale=ca&sort=title'))->toBe([$catalan, $every]);
});

it('counts only the records in a language before it is made public', function (): void {
    $content = ContentFixture::create();
    $content->localeStatuses(['en' => 'hidden']);
    $every = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Només']], locales: ['ca']);
    $english = $content->record($content->newsModel, ['title' => ['ca' => 'Buit']], locales: ['ca', 'en']);
    $check = static fn(string $code): Response => adminCall($content, 'locales.check', ['code' => $code]);

    expect(json($check('en'), 'total'))->toBe(2)
        ->and(json($check('en'), 'models.0.samples'))->toEqualCanonicalizing([$every, $english])
        // A language the project does not have yet: only records that follow every language.
        ->and(json($check('fr'), 'models.0.samples'))->toBe([$every]);
});

it('keeps the languages of each record when translation is turned on or off', function (): void {
    $content = ContentFixture::create();
    $kicker = $content->addField($content->newsModel, ['apiKey' => 'kicker', 'type' => 'text', 'label' => 'Kicker']);
    $every = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'price' => 4, 'kicker' => 'K']);
    $english = $content->record($content->newsModel, ['title' => ['en' => 'Hello'], 'price' => 3, 'kicker' => 'K'], publish: false, locales: ['en']);
    $spanish = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'es' => 'Hola'], 'kicker' => 'K'], publish: false, locales: ['ca', 'es']);
    $stored = static fn(string $id, string $field): mixed => (new Container($content->paths))->records()->find($id)?->draft[$field] ?? null;

    changeTranslation($content, $content->newsModel, $content->fields['price'], true);
    changeTranslation($content, $content->newsModel, $kicker, true, ['copyToAll' => true]);
    $off = changeTranslation($content, $content->newsModel, $content->fields['title'], false, ['fromLocale' => 'en']);

    expect($stored($every, $content->fields['price']))->toBe(['ca' => 4])
        // Not written in the primary language: the value goes to the record's first one.
        ->and($stored($english, $content->fields['price']))->toBe(['en' => 3])
        ->and($stored($spanish, $kicker))->toBe(['ca' => 'K', 'es' => 'K'])
        ->and($stored($every, $kicker))->toBe(['ca' => 'K', 'en' => 'K', 'es' => 'K'])
        ->and($stored($every, $content->fields['title']))->toBe('Hello')
        ->and($stored($spanish, $content->fields['title']))->toBeNull()
        ->and(json($off, 'job.report.converted'))->toBe(['kept' => 1, 'changed' => 1, 'cleared' => 1])
        ->and(json(adminCall($content, 'records.get', ['id' => $spanish]), 'record.locales'))->toBe(['ca', 'es']);
});

it('drops languages removed from the project from record lists, never leaving a record without one', function (): void {
    $content = ContentFixture::create();
    $content->localeStatuses(['es' => 'public']);
    $token = $content->contentToken();
    $bilingual = $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'es' => 'Hola']], locales: ['ca', 'es']);
    $spanish = $content->record($content->newsModel, ['title' => ['es' => 'Solo']], locales: ['es']);
    adminCall($content, 'locales.update', ['locales' => [
        ['code' => 'ca', 'name' => 'Català', 'status' => 'public'],
        ['code' => 'en', 'name' => 'English', 'status' => 'public'],
    ]]);
    $stored = static fn(string $id): ?array => (new Container($content->paths))->records()->find($id)?->draftLocales;

    expect(json(adminCall($content, 'records.get', ['id' => $bilingual]), 'record.locales'))->toBe(['ca'])
        // Both versions lost the same language: nothing to publish.
        ->and(json(adminCall($content, 'records.get', ['id' => $bilingual]), 'record.status'))->toBe('published')
        ->and(json(adminCall($content, 'dashboard.get'), 'models.2.records.changed'))->toBe(0)
        // No language of its list is left: it follows every language.
        ->and(json(adminCall($content, 'records.get', ['id' => $spanish]), 'record.locales'))->toBeNull()
        ->and(siteIds($content, 'locale=en', $token))->toBe([$spanish])
        ->and($stored($bilingual))->toBe(['ca', 'es']);

    adminCall($content, 'records.update', ['id' => $bilingual, 'version' => versionOf($content->paths, $bilingual), 'values' => []]);
    adminCall($content, 'records.update', ['id' => $spanish, 'version' => versionOf($content->paths, $spanish), 'values' => []]);

    expect($stored($bilingual))->toBe(['ca'])
        ->and($stored($spanish))->toBeNull();
});

it('changes record languages as other record writes, not while the model converts', function (): void {
    $content = ContentFixture::create();
    $id = $content->record($content->newsModel, ['title' => ['ca' => 'Hola']], publish: false);
    $readOnly = json(adminCall($content, 'tokens.create', ['name' => 'Reader', 'role' => 'admin', 'readOnly' => true]), 'secret');
    adminCall($content, 'fields.convert', ['modelId' => $content->newsModel, 'id' => $content->fields['price'], 'localized' => true]);
    $job = json(adminCall($content, 'jobs.list', ['modelId' => $content->newsModel]), 'jobs.0.id');
    adminCall($content, 'jobs.run', ['id' => $job]);
    adminCall($content, 'jobs.confirm', ['id' => $job]);

    expect(json(operation($content->paths, is_string($readOnly) ? $readOnly : '', 'records.removeLocale', ['id' => $id, 'version' => versionOf($content->paths, $id), 'locale' => 'es']), 'reason'))->toBe('read_only')
        ->and(json(adminCall($content, 'records.removeLocale', ['id' => $id, 'version' => versionOf($content->paths, $id), 'locale' => 'es']), 'reason'))->toBe('converting')
        ->and(json(adminCall($content, 'records.addLocale', ['id' => $id, 'version' => versionOf($content->paths, $id), 'locale' => 'es']), 'reason'))->toBe('converting')
        ->and(json(adminCall($content, 'samples.keep', ['ids' => [$id]]), 'results'))->toBe([['id' => $id, 'status' => 'converting']]);
});
