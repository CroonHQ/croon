<?php

declare(strict_types=1);

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\Environment;
use Croon\Database\Migrations\AddRecordSampleEdited;
use Croon\Operations\Samples\GenerateSamples;
use Croon\Operations\Samples\KeepAllSamples;
use Croon\Operations\Samples\KeepSamples;
use Croon\Paths;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\MediaFiles;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes samples of a model and returns the answer's body.
 *
 * @param  array<string, mixed>  $input
 * @return array<mixed>
 */
function samplesOf(ContentFixture $content, string $modelId, array $input = []): array
{
    $response = operation($content->paths, $content->session, 'samples.generate', ['modelId' => $modelId] + $input);

    return $response->getStatusCode() === 200 ? body($response) : throw new LogicException('samples.generate failed: ' . $response->getContent());
}

/**
 * The records of a model as `records.list` answers them.
 *
 * @return list<array<mixed>>
 */
function sampleRecords(ContentFixture $content, string $modelId): array
{
    $records = json(operation($content->paths, $content->session, 'records.list', ['modelId' => $modelId, 'limit' => 100]), 'records');

    return is_array($records) ? array_values(array_filter($records, is_array(...))) : [];
}

/**
 * The value at a dotted path of nested arrays, or null when it is not there.
 */
function sampleAt(mixed $data, string $path): mixed
{
    foreach (explode('.', $path) as $key) {
        $data = is_array($data) ? $data[$key] ?? null : null;
    }

    return $data;
}

/**
 * The texts of a list, or of one column of its rows.
 *
 * @return list<string>
 */
function sampleTexts(mixed $list, ?string $column = null): array
{
    $list = is_array($list) ? $list : [];

    return array_values(array_filter($column === null ? $list : array_column(array_filter($list, is_array(...)), $column), is_string(...)));
}

function sampleEnvironment(Paths $paths, Environment $environment): void
{
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $environment, $config->schemaEditing, $config->secret, $config->database));
}

it('makes sample records in every language, related to records made for them', function (): void {
    $content = ContentFixture::create();
    $answer = samplesOf($content, $content->newsModel, ['count' => 4]);
    $categories = sampleRecords($content, $content->categoryModel);
    $news = sampleRecords($content, $content->newsModel);

    expect($answer['unfilled'])->toBe([])
        ->and(array_count_values(sampleTexts($answer['created'], 'modelId')))->toBe([$content->categoryModel => 3, $content->newsModel => 4])
        ->and(array_column(array_filter(is_array($answer['created']) ? $answer['created'] : [], is_array(...)), 'published'))->toBe(array_fill(0, 7, true))
        ->and($categories)->toHaveCount(3)
        ->and($news)->toHaveCount(4);

    foreach ($news as $record) {
        $titles = sampleTexts(sampleAt($record, 'draft.title'));

        expect($record['sample'] ?? null)->toBeTrue()
            ->and($record['status'] ?? null)->toBe('published')
            ->and($record['locales'] ?? null)->toBeNull()
            ->and(sampleAt($record, 'draft.title'))->toHaveKeys(['ca', 'en', 'es'])
            ->and(array_unique($titles))->toHaveCount(3)
            ->and(sampleAt($record, 'draft.price'))->toBeNumeric()
            ->and(sampleAt($record, 'draft.featured'))->toBeBool()
            ->and(array_diff(sampleTexts(sampleAt($record, 'draft.tags')), ['red', 'blue']))->toBe([])
            ->and(sampleTexts($categories, 'id'))->toContain(sampleAt($record, 'draft.category'))
            ->and(sampleAt($record, 'draft.body'))->toBeString();
    }
});

it('links samples to the records a model already has instead of making more', function (): void {
    $content = ContentFixture::create();
    $category = $content->record($content->categoryModel, ['name' => 'Culture']);
    $answer = samplesOf($content, $content->newsModel, ['count' => 2, 'publish' => false]);

    expect($answer['created'])->toHaveCount(2)
        ->and(sampleTexts($answer['created'], 'modelId'))->toBe([$content->newsModel, $content->newsModel])
        ->and(sampleAt($answer, 'created.0.published'))->toBeFalse()
        ->and(array_map(static fn(array $record): mixed => sampleAt($record, 'draft.category'), sampleRecords($content, $content->newsModel)))->toBe([$category, $category])
        ->and(sampleAt(sampleRecords($content, $content->categoryModel), '0.sample'))->toBeFalse();
});

it('makes values the validations of each field accept', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'localized' => true, 'settings' => ['source' => $content->fields['title']], 'validations' => ['unique' => true]]);
    $content->addField($content->newsModel, ['apiKey' => 'summary', 'type' => 'text', 'label' => 'Summary', 'validations' => ['length' => ['min' => 60, 'max' => 80]]]);
    $content->addField($content->newsModel, ['apiKey' => 'intro', 'type' => 'longText', 'label' => 'Intro', 'settings' => ['format' => 'html'], 'validations' => ['length' => ['max' => 40]]]);
    $content->addField($content->newsModel, ['apiKey' => 'stars', 'type' => 'number', 'label' => 'Stars', 'settings' => ['integer' => true], 'validations' => ['range' => ['min' => 1, 'max' => 5]]]);
    $content->addField($content->newsModel, ['apiKey' => 'ratio', 'type' => 'number', 'label' => 'Ratio', 'validations' => ['range' => ['min' => 0.5, 'max' => 0.75]]]);
    $content->addField($content->newsModel, ['apiKey' => 'kind', 'type' => 'text', 'label' => 'Kind', 'validations' => ['values' => ['note', 'report']]]);
    $content->addField($content->newsModel, ['apiKey' => 'code', 'type' => 'text', 'label' => 'Code', 'validations' => ['pattern' => ['regex' => '^[A-Z]{3}-\d{4}$', 'description' => 'Three letters and four digits']]]);
    $answer = samplesOf($content, $content->newsModel, ['count' => 5]);

    expect($answer['unfilled'])->toBe([['modelId' => $content->newsModel, 'field' => 'code', 'reason' => 'no_sample']]);

    foreach (sampleRecords($content, $content->newsModel) as $record) {
        $summary = sampleAt($record, 'draft.summary');
        $intro = sampleAt($record, 'draft.intro');

        expect(sampleAt($record, 'draft.slug.ca'))->toMatch('/^[a-z0-9]+(-[a-z0-9]+)*$/')
            ->and(mb_strlen(is_string($summary) ? $summary : ''))->toBeGreaterThanOrEqual(60)->toBeLessThanOrEqual(80)
            ->and(mb_strlen(is_string($intro) ? $intro : ''))->toBeGreaterThan(7)->toBeLessThanOrEqual(40)
            ->and($intro)->toStartWith('<p>')
            ->and(sampleAt($record, 'draft.stars'))->toBeInt()->toBeGreaterThanOrEqual(1)->toBeLessThanOrEqual(5)
            ->and(sampleAt($record, 'draft.ratio'))->toBeGreaterThanOrEqual(0.5)->toBeLessThanOrEqual(0.75)
            ->and(['note', 'report'])->toContain(sampleAt($record, 'draft.kind'))
            ->and(sampleAt($record, 'draft'))->not->toHaveKey('code');
    }
});

it('fills fields with values that fit their names, and with their type\'s when the field would refuse those', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->newsModel, ['apiKey' => 'contactPhone', 'type' => 'text', 'label' => 'Phone']);
    $content->addField($content->newsModel, ['apiKey' => 'ticketPrice', 'type' => 'number', 'label' => 'Ticket price', 'validations' => ['range' => ['min' => 0, 'max' => 1000]]]);
    $content->addField($content->newsModel, ['apiKey' => 'city', 'type' => 'text', 'label' => 'City', 'validations' => ['length' => ['min' => 30]]]);
    $content->addField($content->newsModel, ['apiKey' => 'year', 'type' => 'number', 'label' => 'Year', 'settings' => ['integer' => true], 'validations' => ['range' => ['max' => 100]]]);
    samplesOf($content, $content->newsModel, ['count' => 5]);

    foreach (sampleRecords($content, $content->newsModel) as $record) {
        $city = sampleAt($record, 'draft.city');

        expect(sampleAt($record, 'draft.contactPhone'))->toMatch('/^\+1 \d{3} 555 01\d{2}$/')
            ->and(sampleAt($record, 'draft.ticketPrice'))->toBeGreaterThanOrEqual(4)->toBeLessThanOrEqual(500)
            ->and(mb_strlen(is_string($city) ? $city : ''))->toBeGreaterThanOrEqual(30)
            ->and(sampleAt($record, 'draft.year'))->toBeInt()->toBeLessThanOrEqual(100);
    }
});

it('makes the unique slug of a named field from its type\'s sample, which does not run out', function (): void {
    $content = ContentFixture::create();
    $company = $content->addField($content->newsModel, ['apiKey' => 'company', 'type' => 'text', 'label' => 'Company']);
    $content->addField($content->newsModel, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'settings' => ['source' => $company], 'validations' => ['unique' => true]]);
    samplesOf($content, $content->newsModel, ['count' => 20]);
    $slugs = sampleTexts(array_map(static fn(array $record): mixed => sampleAt($record, 'draft.slug'), sampleRecords($content, $content->newsModel)));

    expect($slugs)->toHaveCount(20)
        ->and(array_unique($slugs))->toHaveCount(20);
});

it('fills every field type, with blocks at every depth', function (): void {
    $content = ContentFixture::create();
    $block = static function (string $apiKey) use ($content): string {
        $id = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => $apiKey, 'kind' => 'block', 'label' => ucfirst($apiKey)]), 'model.id');

        return is_string($id) ? $id : throw new LogicException('No block model.');
    };
    $quote = $block('quote');
    $columns = $block('columns');
    $content->addField($quote, ['apiKey' => 'text', 'type' => 'text', 'label' => 'Text', 'required' => true]);
    $content->addField($quote, ['apiKey' => 'topic', 'type' => 'relation', 'label' => 'Topic', 'settings' => ['models' => [$content->categoryModel]]]);
    $content->addField($columns, ['apiKey' => 'items', 'type' => 'blocks', 'label' => 'Items', 'settings' => ['models' => [$quote], 'min' => 2]]);

    foreach ([
        ['apiKey' => 'sections', 'type' => 'blocks', 'settings' => ['models' => [$columns]]],
        ['apiKey' => 'hero', 'type' => 'blocks', 'settings' => ['models' => [$quote], 'single' => true]],
        ['apiKey' => 'notes', 'type' => 'longText', 'settings' => ['format' => 'markdown']],
        ['apiKey' => 'date', 'type' => 'dateTime'],
        ['apiKey' => 'day', 'type' => 'dateTime', 'settings' => ['includeTime' => false]],
        ['apiKey' => 'mood', 'type' => 'select', 'settings' => ['options' => [['value' => 'calm', 'label' => 'Calm'], ['value' => 'loud', 'label' => 'Loud']]]],
        ['apiKey' => 'site', 'type' => 'url'],
        ['apiKey' => 'contact', 'type' => 'email'],
        ['apiKey' => 'related', 'type' => 'relations', 'settings' => ['models' => [$content->categoryModel]]],
        ['apiKey' => 'more', 'type' => 'link', 'settings' => ['models' => [$content->categoryModel]]],
        ['apiKey' => 'elsewhere', 'type' => 'link'],
        ['apiKey' => 'accent', 'type' => 'color'],
        ['apiKey' => 'extra', 'type' => 'json'],
        ['apiKey' => 'place', 'type' => 'location'],
        ['apiKey' => 'sharing', 'type' => 'seo', 'localized' => true],
    ] as $field) {
        $content->addField($content->newsModel, $field + ['label' => ucfirst($field['apiKey'])]);
    }

    $answer = samplesOf($content, $content->newsModel, ['count' => 3]);
    $categories = sampleTexts(sampleRecords($content, $content->categoryModel), 'id');

    expect($answer['unfilled'])->toBe([]);

    foreach (sampleRecords($content, $content->newsModel) as $record) {
        $items = sampleAt($record, 'draft.sections.0.values.items');

        expect($record['status'] ?? null)->toBe('published')
            ->and(sampleAt($record, 'draft.sections.0.type'))->toBe($columns)
            ->and(is_array($items) ? count($items) : 0)->toBeGreaterThanOrEqual(2)
            ->and(sampleAt($items, '0.values.text'))->toBeString()
            ->and($categories)->toContain(sampleAt($items, '0.values.topic'))
            ->and(sampleAt($record, 'draft.hero'))->toHaveCount(1)
            ->and(sampleAt($record, 'draft.notes'))->toContain("\n\n")
            ->and(sampleAt($record, 'draft.date'))->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/')
            ->and(sampleAt($record, 'draft.day'))->toMatch('/^\d{4}-\d\d-\d\d$/')
            ->and(['calm', 'loud'])->toContain(sampleAt($record, 'draft.mood'))
            ->and(sampleAt($record, 'draft.site'))->toStartWith('https://example.com/')
            ->and(sampleAt($record, 'draft.contact'))->toEndWith('@example.com')
            ->and(array_diff(sampleTexts(sampleAt($record, 'draft.related')), $categories))->toBe([])
            ->and(sampleAt($record, 'draft.related'))->not->toBeEmpty()
            ->and(sampleAt($record, 'draft.more.type'))->toBe('record')
            ->and(sampleAt($record, 'draft.elsewhere.type'))->toBe('path')
            ->and(sampleAt($record, 'draft.accent'))->toMatch('/^#[0-9a-f]{6}$/')
            ->and(sampleAt($record, 'draft.extra'))->toHaveKeys(['label', 'value'])
            ->and(sampleAt($record, 'draft.place'))->toHaveKeys(['latitude', 'longitude'])
            ->and(sampleAt($record, 'draft.sharing.ca'))->toHaveKeys(['title', 'description']);
    }
});

it('links the samples of a model that points at itself to the ones made before', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'parent', 'type' => 'relation', 'label' => 'Parent', 'settings' => ['models' => [$content->categoryModel]]]);
    $answer = samplesOf($content, $content->categoryModel, ['count' => 3]);
    $parents = array_map(static fn(array $record): mixed => sampleAt($record, 'draft.parent'), sampleRecords($content, $content->categoryModel));

    expect($answer['created'])->toHaveCount(3)
        ->and($answer['unfilled'])->toBe([])
        ->and(array_filter($parents))->toHaveCount(2);
});

/**
 * The library's sample assets, as `assets.get` answers them, oldest first.
 *
 * @return list<array<mixed>>
 */
function sampleAssets(ContentFixture $content): array
{
    $assets = json(operation($content->paths, $content->session, 'assets.list', ['limit' => 100, 'sort' => 'oldest']), 'assets');

    return array_values(array_filter(is_array($assets) ? $assets : [], static fn(mixed $asset): bool => is_array($asset) && ($asset['sample'] ?? false) === true));
}

it('fills image fields with sample images drawn for them, a few of each shape', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover', 'required' => true]);
    $content->addField($content->categoryModel, ['apiKey' => 'photos', 'type' => 'gallery', 'label' => 'Photos']);
    $content->addField($content->categoryModel, ['apiKey' => 'banner', 'type' => 'media', 'label' => 'Banner', 'settings' => ['aspectRatio' => '16:9']]);
    $photo = MediaFiles::asset($content->paths, $content->session, 'Photo.jpg', MediaFiles::jpeg());
    $answer = samplesOf($content, $content->categoryModel, ['count' => 6]);
    $images = sampleAssets($content);
    $wide = array_values(array_filter($images, static fn(array $image): bool => $image['height'] === 900));
    $photographs = array_values(array_filter($images, static fn(array $image): bool => $image['height'] === 1067));
    $records = sampleRecords($content, $content->categoryModel);
    $values = static fn(string $field): array => sampleTexts(array_map(static fn(array $record): mixed => sampleAt($record, "draft.{$field}"), $records));
    $photos = array_merge(...array_map(static fn(array $record): array => sampleTexts(sampleAt($record, 'draft.photos')), $records));

    expect($answer['unfilled'])->toBe([])
        ->and(sampleAt($answer, 'created.0.published'))->toBeTrue()
        ->and($images)->toHaveCount(6)
        ->and(array_unique(sampleTexts($images, 'mime')))->toBe(['image/png'])
        ->and(array_column($images, 'width'))->each->toBe(1600)
        ->and($wide)->toHaveCount(3)
        ->and($photographs)->toHaveCount(3)
        ->and($values('cover'))->toHaveCount(6)
        ->and($values('banner'))->toHaveCount(6)
        ->and($photos)->not->toBeEmpty()
        ->and(array_diff([...$values('cover'), ...$photos], sampleTexts($images, 'id')))->toBe([])
        ->and(array_diff($values('banner'), sampleTexts($wide, 'id')))->toBe([])
        ->and(in_array($photo, [...$values('cover'), ...$values('banner'), ...$photos], true))->toBeFalse()
        ->and(json(operation($content->paths, $content->session, 'samples.list'), 'assets'))->toBe(6);

    samplesOf($content, $content->categoryModel, ['count' => 2]);

    expect(sampleAssets($content))->toHaveCount(6);
});

it('chooses among the library for fields that take no images, and leaves them empty while nothing fits', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'clip', 'type' => 'media', 'label' => 'Clip', 'settings' => ['kinds' => ['video']]]);
    $empty = samplesOf($content, $content->categoryModel, ['count' => 1]);

    expect($empty['unfilled'])->toBe([['modelId' => $content->categoryModel, 'field' => 'clip', 'reason' => 'no_assets']])
        ->and(sampleAssets($content))->toBe([]);
});

it('draws sample images an agent did not upload only when there are not enough', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $uploaded = jsonText(MediaFiles::create($content->paths, $content->session, 'Harbour.jpg', MediaFiles::jpeg(), ['sample' => true]), 'asset.id');
    samplesOf($content, $content->categoryModel, ['count' => 1]);
    $images = sampleAssets($content);

    expect($images)->toHaveCount(3)
        ->and(sampleTexts($images, 'id')[0])->toBe($uploaded);
});

it('draws no images for someone who does not manage media, nor more than one that does not fit', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $content->addField($content->newsModel, ['apiKey' => 'thumb', 'type' => 'media', 'label' => 'Thumb', 'settings' => ['maxSize' => 1000]]);
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', ['name' => 'Builder', 'permissions' => ['schema.manage', 'content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    createUser($content->paths, $role, 'grace@example.com');
    $builder = signIn($content->paths, 'grace@example.com');
    $withoutMedia = operation($content->paths, $builder, 'samples.generate', ['modelId' => $content->categoryModel, 'count' => 2]);
    $tooLarge = samplesOf($content, $content->newsModel, ['count' => 3]);

    expect(json($withoutMedia, 'unfilled'))->toBe([['modelId' => $content->categoryModel, 'field' => 'cover', 'reason' => 'no_assets']])
        ->and(sampleAt($tooLarge, 'unfilled'))->toContain(['modelId' => $content->newsModel, 'field' => 'thumb', 'reason' => 'no_assets'])
        ->and(sampleAssets($content))->toHaveCount(1);
});

it('removes the sample images it drew when it makes nothing', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $content->addField($content->categoryModel, ['apiKey' => 'rank', 'type' => 'number', 'label' => 'Rank', 'settings' => ['integer' => true], 'validations' => ['unique' => true, 'range' => ['min' => 1, 'max' => 1]]]);
    $response = operation($content->paths, $content->session, 'samples.generate', ['modelId' => $content->categoryModel, 'count' => 2]);

    expect($response->getStatusCode())->toBe(422)
        ->and(sampleAssets($content))->toBe([])
        ->and(glob($content->paths->media() . '/*'))->toBe([]);
});

it('marks the files an agent uploads as samples, in development only', function (): void {
    $content = ContentFixture::create();
    $sample = MediaFiles::create($content->paths, $content->session, 'Harbour.jpg', MediaFiles::jpeg(), ['sample' => true]);
    $real = MediaFiles::create($content->paths, $content->session, 'Logo.png', MediaFiles::png());
    $invalid = MediaFiles::create($content->paths, $content->session, 'Hills.webp', MediaFiles::webp(), ['sample' => 'yes']);
    sampleEnvironment($content->paths, Environment::Production);
    $elsewhere = MediaFiles::create($content->paths, $content->session, 'Field.png', MediaFiles::png(32, 32), ['sample' => true]);

    expect(json($sample, 'asset.sample'))->toBeTrue()
        ->and(json($real, 'asset.sample'))->toBeFalse()
        ->and(json($invalid, 'errors'))->toBe(['sample' => 'invalid'])
        ->and($elsewhere->getStatusCode())->toBe(403)
        ->and(json($elsewhere, 'reason'))->toBe('development_only');
});

it('keeps a sample file as one in development, and makes it ordinary when someone changes it elsewhere', function (): void {
    $content = ContentFixture::create();
    $retouched = jsonText(MediaFiles::create($content->paths, $content->session, 'Harbour.jpg', MediaFiles::jpeg(), ['sample' => true]), 'asset.id');
    $kept = jsonText(MediaFiles::create($content->paths, $content->session, 'Hills.png', MediaFiles::png(), ['sample' => true]), 'asset.id');
    $sample = static fn(string $id): mixed => json(operation($content->paths, $content->session, 'assets.get', ['id' => $id]), 'asset.sample');
    operation($content->paths, $content->session, 'assets.update', ['id' => $retouched, 'alt' => ['ca' => 'Un port']]);
    $inDevelopment = $sample($retouched);
    sampleEnvironment($content->paths, Environment::Production);
    operation($content->paths, $content->session, 'assets.update', ['id' => $kept, 'alt' => []]);
    operation($content->paths, $content->session, 'assets.update', ['id' => $retouched, 'alt' => ['ca' => 'El nostre port']]);

    expect($inDevelopment)->toBeTrue()
        ->and($sample($kept))->toBeTrue()
        ->and($sample($retouched))->toBeFalse();
});

it('makes a sample file ordinary when its focal point moves or its file is replaced elsewhere', function (): void {
    $content = ContentFixture::create();
    $create = static fn(string $name, string $bytes): string => jsonText(MediaFiles::create($content->paths, $content->session, $name, $bytes, ['sample' => true]), 'asset.id');
    [$focused, $replaced] = [$create('Harbour.jpg', MediaFiles::jpeg()), $create('Hills.png', MediaFiles::png())];
    $sample = static fn(string $id): mixed => json(operation($content->paths, $content->session, 'assets.get', ['id' => $id]), 'asset.sample');
    sampleEnvironment($content->paths, Environment::Production);
    $moved = operation($content->paths, $content->session, 'assets.update', ['id' => $focused, 'focalPoint' => ['x' => 0.25, 'y' => 0.5]]);
    $swapped = operation($content->paths, $content->session, 'assets.replace', ['id' => $replaced, 'upload' => MediaFiles::upload($content->paths, $content->session, 'Field.png', MediaFiles::png(32, 32))]);

    expect($moved->getStatusCode())->toBe(200)
        ->and($swapped->getStatusCode())->toBe(200)
        ->and($sample($focused))->toBeFalse()
        ->and($sample($replaced))->toBeFalse();
});

it('removes the sample files nothing uses once their records go, and no others', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $photo = MediaFiles::asset($content->paths, $content->session, 'Photo.jpg', MediaFiles::jpeg());
    samplesOf($content, $content->categoryModel, ['count' => 3]);
    jsonText(MediaFiles::create($content->paths, $content->session, 'Harbour.jpg', MediaFiles::jpeg(32, 32), ['sample' => true]), 'asset.id');
    $kept = sampleTexts(sampleAssets($content), 'id')[0];
    $real = $content->record($content->categoryModel, ['name' => 'Culture', 'cover' => $kept]);
    $removal = operation($content->paths, $content->session, 'samples.delete');

    expect(body($removal))->toBe(['deleted' => 3, 'deletedAssets' => 3, 'remaining' => 0])
        ->and(sampleTexts(sampleAssets($content), 'id'))->toBe([$kept])
        ->and(json(operation($content->paths, $content->session, 'assets.get', ['id' => $photo]), 'asset.id'))->toBe($photo)
        ->and(sampleTexts(sampleRecords($content, $content->categoryModel), 'id'))->toBe([$real])
        ->and(glob($content->paths->media() . '/*'))->toHaveCount(2);
});

it('counts the sample files nothing uses, which removing samples deletes', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $used = jsonText(MediaFiles::create($content->paths, $content->session, 'Harbour.jpg', MediaFiles::jpeg(), ['sample' => true]), 'asset.id');
    MediaFiles::create($content->paths, $content->session, 'Hills.png', MediaFiles::png(), ['sample' => true]);
    $content->record($content->categoryModel, ['name' => 'Culture', 'cover' => $used]);
    $list = static fn(): mixed => body(operation($content->paths, $content->session, 'samples.list'));
    $before = $list();
    $removal = body(operation($content->paths, $content->session, 'samples.delete'));

    expect(sampleAt($before, 'assets'))->toBe(2)
        ->and(sampleAt($before, 'unusedAssets'))->toBe(1)
        ->and($removal)->toBe(['deleted' => 0, 'deletedAssets' => 1, 'remaining' => 0])
        ->and(sampleAt($list(), 'assets'))->toBe(1)
        ->and(sampleAt($list(), 'unusedAssets'))->toBe(0);
});

it('leaves the sample files to the next call when the records fill the batch', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover', 'required' => true]);
    samplesOf($content, $content->categoryModel, ['count' => 50]);
    samplesOf($content, $content->categoryModel, ['count' => 50]);
    $first = body(operation($content->paths, $content->session, 'samples.delete'));
    $second = body(operation($content->paths, $content->session, 'samples.delete'));

    expect($first)->toBe(['deleted' => 100, 'deletedAssets' => 0, 'remaining' => 3])
        ->and($second)->toBe(['deleted' => 0, 'deletedAssets' => 3, 'remaining' => 0])
        ->and(sampleAssets($content))->toBe([]);
});

it('leaves sample files to those who manage media', function (): void {
    $content = ContentFixture::create();
    MediaFiles::create($content->paths, $content->session, 'Harbour.jpg', MediaFiles::jpeg(), ['sample' => true]);
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', ['name' => 'Builder', 'permissions' => ['schema.manage', 'content.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    createUser($content->paths, $role, 'grace@example.com');
    $builder = signIn($content->paths, 'grace@example.com');

    expect(json(operation($content->paths, $builder, 'samples.list'), 'assets'))->toBe(0)
        ->and(body(operation($content->paths, $builder, 'samples.delete')))->toBe(['deleted' => 0, 'deletedAssets' => 0, 'remaining' => 0])
        ->and(sampleAssets($content))->toHaveCount(1);
});

it('makes the one record of a singleton, and none of a block model', function (): void {
    $content = ContentFixture::create();
    $block = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote']), 'model.id');
    $made = samplesOf($content, $content->pageModel, ['count' => 5]);
    $again = operation($content->paths, $content->session, 'samples.generate', ['modelId' => $content->pageModel]);
    $ofBlock = operation($content->paths, $content->session, 'samples.generate', ['modelId' => $block]);

    expect($made['created'])->toHaveCount(1)
        ->and($again->getStatusCode())->toBe(403)
        ->and(json($again, 'reason'))->toBe('singleton_exists')
        ->and($ofBlock->getStatusCode())->toBe(403)
        ->and(json($ofBlock, 'reason'))->toBe('block_model');
});

it('checks the input of samples.generate', function (): void {
    $content = ContentFixture::create();
    $errors = static fn(mixed $count = 10, mixed $publish = true, ?string $modelId = null): mixed => json(
        operation($content->paths, $content->session, 'samples.generate', ['modelId' => $modelId, 'count' => $count, 'publish' => $publish]),
        'errors',
    );

    expect($errors())->toBe(['modelId' => 'required'])
        ->and($errors(0, modelId: $content->newsModel))->toBe(['count' => 'invalid'])
        ->and($errors(51, modelId: $content->newsModel))->toBe(['count' => 'invalid'])
        ->and($errors(publish: 'yes', modelId: $content->newsModel))->toBe(['publish' => 'invalid'])
        ->and(operation($content->paths, $content->session, 'samples.generate', ['modelId' => 'm_missing00000'])->getStatusCode())->toBe(404);
});

it('makes nothing when a unique field cannot take another value', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'rank', 'type' => 'number', 'label' => 'Rank', 'settings' => ['integer' => true], 'validations' => ['unique' => true, 'range' => ['min' => 1, 'max' => 1]]]);
    $response = operation($content->paths, $content->session, 'samples.generate', ['modelId' => $content->categoryModel, 'count' => 2]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe(['rank' => 'not_unique'])
        ->and(sampleRecords($content, $content->categoryModel))->toBe([]);
});

it('marks the records an agent writes as samples', function (): void {
    $content = ContentFixture::create();
    $create = static fn(string $name, mixed $sample): Response => operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => $name], 'sample' => $sample]);
    $sample = jsonText($create('Architecture', true), 'record.id');
    $real = jsonText($create('Culture', false), 'record.id');
    operation($content->paths, $content->session, 'records.update', ['id' => $sample, 'version' => versionOf($content->paths, $sample), 'values' => ['name' => 'Buildings'], 'publish' => true]);

    expect(json(operation($content->paths, $content->session, 'records.get', ['id' => $sample]), 'record.sample'))->toBeTrue()
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $real]), 'record.sample'))->toBeFalse()
        ->and(json($create('Design', 'yes'), 'errors'))->toBe(['sample' => 'invalid'])
        ->and(json(operation($content->paths, $content->session, 'samples.list'), 'models'))->toBe([['modelId' => $content->categoryModel, 'samples' => 1, 'published' => 1, 'edited' => 0, 'linked' => 0]]);
});

it('deletes the sample records of a model or of all, and no others', function (): void {
    $content = ContentFixture::create();
    $real = $content->record($content->categoryModel, ['name' => 'Culture']);
    samplesOf($content, $content->newsModel, ['count' => 3]);
    samplesOf($content, $content->categoryModel, ['count' => 2]);
    samplesOf($content, $content->pageModel);
    $list = static fn(): mixed => body(operation($content->paths, $content->session, 'samples.list'));

    expect($list())->toBe(['available' => true, 'models' => [
        ['modelId' => $content->categoryModel, 'samples' => 2, 'published' => 2, 'edited' => 0, 'linked' => 0],
        ['modelId' => $content->pageModel, 'samples' => 1, 'published' => 1, 'edited' => 0, 'linked' => 0],
        ['modelId' => $content->newsModel, 'samples' => 3, 'published' => 3, 'edited' => 0, 'linked' => 0],
    ], 'linked' => 0, 'assets' => 0, 'unusedAssets' => 0]);

    $ofNews = operation($content->paths, $content->session, 'samples.delete', ['modelId' => $content->newsModel]);

    expect(body($ofNews))->toBe(['deleted' => 3, 'deletedAssets' => 0, 'remaining' => 0])
        ->and(sampleRecords($content, $content->newsModel))->toBe([])
        ->and(sampleRecords($content, $content->categoryModel))->toHaveCount(3);

    $all = operation($content->paths, $content->session, 'samples.delete');

    expect(body($all))->toBe(['deleted' => 3, 'deletedAssets' => 0, 'remaining' => 0])
        ->and(sampleTexts(sampleRecords($content, $content->categoryModel), 'id'))->toBe([$real])
        ->and($list())->toBe(['available' => true, 'models' => [], 'linked' => 0, 'assets' => 0, 'unusedAssets' => 0])
        ->and(json(operation($content->paths, $content->session, 'samples.delete', ['modelId' => 'm_missing00000']), 'status'))->toBe(404);
});

it('makes samples in development only, and removes them anywhere', function (): void {
    $content = ContentFixture::create();
    samplesOf($content, $content->categoryModel, ['count' => 2]);
    sampleEnvironment($content->paths, Environment::Production);
    $generate = operation($content->paths, $content->session, 'samples.generate', ['modelId' => $content->categoryModel]);
    $create = operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Culture'], 'sample' => true]);

    expect($generate->getStatusCode())->toBe(403)
        ->and(json($generate, 'reason'))->toBe('development_only')
        ->and($create->getStatusCode())->toBe(403)
        ->and(json($create, 'reason'))->toBe('development_only')
        ->and(json(operation($content->paths, $content->session, 'samples.list'), 'available'))->toBeFalse()
        ->and(body(operation($content->paths, $content->session, 'samples.delete')))->toBe(['deleted' => 2, 'deletedAssets' => 0, 'remaining' => 0]);
});

it('keeps a sample as one when it is edited in development', function (): void {
    $content = ContentFixture::create();
    $id = sampleAt(samplesOf($content, $content->categoryModel, ['count' => 1]), 'created.0.id');
    $saved = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['name' => 'Retouched'], 'publish' => true]);

    expect(json($saved, 'record.sample'))->toBeTrue()
        ->and(body(operation($content->paths, $content->session, 'samples.delete')))->toBe(['deleted' => 1, 'deletedAssets' => 0, 'remaining' => 0]);
});

it('makes a sample someone saves outside development theirs, so removing samples leaves it', function (): void {
    $content = ContentFixture::create();
    $created = samplesOf($content, $content->categoryModel, ['count' => 3]);
    [$edited, $restored, $untouched] = [sampleAt($created, 'created.0.id'), sampleAt($created, 'created.1.id'), sampleAt($created, 'created.2.id')];
    $translated = sampleAt(samplesOf($content, $content->pageModel), 'created.0.id');
    operation($content->paths, $content->session, 'records.update', ['id' => $restored, 'version' => versionOf($content->paths, $restored), 'values' => ['name' => 'Retouched in development']]);
    $revisions = json(operation($content->paths, $content->session, 'records.revisions', ['id' => $restored]), 'revisions');
    $revision = sampleAt(is_array($revisions) ? array_values($revisions) : [], (string) (count(is_array($revisions) ? $revisions : []) - 1) . '.id');
    sampleEnvironment($content->paths, Environment::Production);

    // Publishing and unpublishing change no value: the record is still as it was made.
    operation($content->paths, $content->session, 'records.unpublish', ['id' => $untouched]);
    operation($content->paths, $content->session, 'records.publish', ['id' => $untouched]);
    $same = operation($content->paths, $content->session, 'records.update', ['id' => $untouched, 'version' => versionOf($content->paths, $untouched), 'values' => []]);
    $shorter = operation($content->paths, $content->session, 'records.removeLocale', ['id' => $translated, 'version' => versionOf($content->paths, $translated), 'locale' => 'es']);
    $saved = operation($content->paths, $content->session, 'records.update', ['id' => $edited, 'version' => versionOf($content->paths, $edited), 'values' => ['name' => 'Our own category']]);
    $back = operation($content->paths, $content->session, 'records.restoreRevision', ['id' => $revision, 'version' => versionOf($content->paths, $restored)]);

    expect(json($saved, 'record.sample'))->toBeFalse()
        ->and(json($same, 'record.sample'))->toBeTrue()
        ->and(json($shorter, 'record.sample'))->toBeFalse()
        ->and($back->getStatusCode())->toBe(200)
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $restored]), 'record.sample'))->toBeFalse()
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $untouched]), 'record.sample'))->toBeTrue()
        ->and(json(operation($content->paths, $content->session, 'samples.list'), 'models'))->toBe([['modelId' => $content->categoryModel, 'samples' => 1, 'published' => 1, 'edited' => 0, 'linked' => 0]])
        ->and(body(operation($content->paths, $content->session, 'samples.delete')))->toBe(['deleted' => 1, 'deletedAssets' => 0, 'remaining' => 0])
        ->and(sampleTexts(sampleRecords($content, $content->categoryModel), 'id'))->toEqualCanonicalizing([$edited, $restored]);
});

it('counts the samples someone else saved since they were made, whoever touched them last', function (): void {
    $content = ContentFixture::create();
    $created = samplesOf($content, $content->categoryModel, ['count' => 3, 'publish' => false]);
    [$theirs, $own] = [sampleAt($created, 'created.0.id'), sampleAt($created, 'created.1.id')];
    createUser($content->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($content->paths, 'grace@example.com');
    operation($content->paths, $editor, 'records.update', ['id' => $theirs, 'version' => versionOf($content->paths, $theirs), 'values' => ['name' => 'Written by the client']]);
    // Its maker publishes and retouches it afterwards: the client's save is still there to lose.
    operation($content->paths, $content->session, 'records.publish', ['id' => $theirs]);
    operation($content->paths, $content->session, 'records.update', ['id' => $theirs, 'version' => versionOf($content->paths, $theirs), 'values' => ['name' => 'Written by the client.']]);
    // A sample only its maker changed, which someone else merely publishes, is nobody else's work.
    operation($content->paths, $content->session, 'records.update', ['id' => $own, 'version' => versionOf($content->paths, $own), 'values' => ['name' => 'Retouched by its maker']]);
    operation($content->paths, $editor, 'records.publish', ['id' => $own]);

    expect(json(operation($content->paths, $content->session, 'samples.list'), 'models'))->toBe([['modelId' => $content->categoryModel, 'samples' => 3, 'published' => 2, 'edited' => 1, 'linked' => 0]]);
});

it('counts the records left with a link to nothing when samples are removed', function (): void {
    $content = ContentFixture::create();
    samplesOf($content, $content->categoryModel, ['count' => 2]);
    [$first, $second] = sampleTexts(sampleRecords($content, $content->categoryModel), 'id');
    $real = $content->record($content->categoryModel, ['name' => 'Culture']);
    $news = static fn(string $category, bool $sample): string => jsonText(operation($content->paths, $content->session, 'records.create', [
        'modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Notícia'], 'category' => $category], 'sample' => $sample,
    ]), 'record.id');
    $news($first, false);
    $news($second, false);
    $news($real, false);
    // A sample that links goes too when every sample does, but stays when only the categories do.
    $news($first, true);
    $list = body(operation($content->paths, $content->session, 'samples.list'));

    expect(sampleAt($list, 'models.0.modelId'))->toBe($content->categoryModel)
        ->and(sampleAt($list, 'models.0.linked'))->toBe(3)
        ->and(sampleAt($list, 'models.1.linked'))->toBe(0)
        ->and(sampleAt($list, 'linked'))->toBe(2);
});

it('keeps the count of edited samples on the record, not in the revisions it keeps', function (): void {
    $content = ContentFixture::create();
    $theirs = sampleTexts(samplesOf($content, $content->categoryModel, ['count' => 1, 'publish' => false])['created'] ?? [], 'id')[0];
    createUser($content->paths, Role::Editor, 'grace@example.com');
    operation($content->paths, signIn($content->paths, 'grace@example.com'), 'records.update', ['id' => $theirs, 'version' => versionOf($content->paths, $theirs), 'values' => ['name' => 'Written by the client']]);
    $connection = testContainer($content->paths)->connection();
    $connection->execute('DELETE FROM ' . $connection->table('record_revisions') . ' WHERE record_id = :id', ['id' => $theirs]);

    expect(json(operation($content->paths, $content->session, 'samples.list'), 'models.0.edited'))->toBe(1);
});

it('marks a sample as edited by someone else only when they change it', function (): void {
    $content = ContentFixture::create();
    [$saved, $restored] = sampleTexts(samplesOf($content, $content->categoryModel, ['count' => 2, 'publish' => false])['created'] ?? [], 'id');
    operation($content->paths, $content->session, 'records.update', ['id' => $restored, 'version' => versionOf($content->paths, $restored), 'values' => ['name' => 'Retouched by its maker']]);
    $revisions = json(operation($content->paths, $content->session, 'records.revisions', ['id' => $restored]), 'revisions');
    createUser($content->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($content->paths, 'grace@example.com');
    // Saving it as it is changes nothing of the maker's work.
    operation($content->paths, $editor, 'records.update', ['id' => $saved, 'version' => versionOf($content->paths, $saved), 'values' => []]);
    $unchanged = testContainer($content->paths)->records()->find($saved)?->sampleEdited;
    operation($content->paths, $editor, 'records.restoreRevision', ['id' => sampleAt($revisions, (string) (count(is_array($revisions) ? $revisions : []) - 1) . '.id'), 'version' => versionOf($content->paths, $restored)]);

    expect($unchanged)->toBeFalse()
        ->and(testContainer($content->paths)->records()->find($restored)?->sampleEdited)->toBeTrue();
});

it('marks the samples that history shows someone else saved when the mark is added', function (): void {
    $content = ContentFixture::create();
    $created = samplesOf($content, $content->categoryModel, ['count' => 2, 'publish' => false]);
    [$theirs, $own] = sampleTexts($created['created'] ?? [], 'id');
    createUser($content->paths, Role::Editor, 'grace@example.com');
    operation($content->paths, signIn($content->paths, 'grace@example.com'), 'records.update', ['id' => $theirs, 'version' => versionOf($content->paths, $theirs), 'values' => ['name' => 'Written by the client']]);
    operation($content->paths, $content->session, 'records.update', ['id' => $own, 'version' => versionOf($content->paths, $own), 'values' => ['name' => 'Retouched by its maker']]);
    $connection = testContainer($content->paths)->connection();
    $connection->execute('UPDATE ' . $connection->table('records') . ' SET sample_edited = 0');

    (new AddRecordSampleEdited())->up($connection);

    expect(testContainer($content->paths)->records()->find($theirs)?->sampleEdited)->toBeTrue()
        ->and(testContainer($content->paths)->records()->find($own)?->sampleEdited)->toBeFalse();
});

it('keeps samples to those who manage the schema', function (): void {
    $content = ContentFixture::create();
    createUser($content->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($content->paths, 'grace@example.com');

    foreach (['samples.list' => [], 'samples.generate' => ['modelId' => $content->categoryModel], 'samples.delete' => []] as $name => $input) {
        expect(operation($content->paths, $editor, $name, $input)->getStatusCode())->toBe(403);
    }

    expect(json(operation($content->paths, $editor, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => 'Culture'], 'sample' => true]), 'record.sample'))->toBeTrue();
});

it('keeps samples from a role that manages the schema but not the content', function (): void {
    $content = ContentFixture::create();
    samplesOf($content, $content->categoryModel, ['count' => 2]);
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', ['name' => 'Structure', 'permissions' => ['schema.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    createUser($content->paths, $role, 'grace@example.com');
    $structure = signIn($content->paths, 'grace@example.com');
    $generate = operation($content->paths, $structure, 'samples.generate', ['modelId' => $content->categoryModel]);
    $delete = operation($content->paths, $structure, 'samples.delete');

    expect($generate->getStatusCode())->toBe(403)
        ->and(json($generate, 'reason'))->toBe('forbidden')
        ->and($delete->getStatusCode())->toBe(403)
        ->and(json($delete, 'reason'))->toBe('forbidden')
        ->and(json(operation($content->paths, $structure, 'samples.list'), 'models'))->toBe([])
        ->and(sampleRecords($content, $content->categoryModel))->toHaveCount(2);
});

it('keeps samples as real content, in development too, changing nothing else', function (): void {
    $content = ContentFixture::create();
    [$kept, $edited, $left] = sampleTexts(samplesOf($content, $content->categoryModel, ['count' => 3])['created'] ?? [], 'id');
    createUser($content->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($content->paths, 'grace@example.com');
    operation($content->paths, $editor, 'records.update', ['id' => $edited, 'version' => versionOf($content->paths, $edited), 'values' => ['name' => 'Written by the client']]);
    $real = $content->record($content->categoryModel, ['name' => 'Culture']);
    $missing = '00000000-0000-7000-8000-000000000001';
    $revisions = static fn(): mixed => json(operation($content->paths, $content->session, 'records.revisions', ['id' => $kept]), 'revisions');
    $connection = testContainer($content->paths)->connection();
    $logged = static fn(): mixed => $connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('content_changes'));
    $before = testContainer($content->paths)->records()->find($kept);
    $history = $revisions();
    $changes = $logged();

    // Whoever may edit the records may keep them, without managing the schema.
    $answer = body(operation($content->paths, $editor, 'samples.keep', ['ids' => [$kept, $edited, $real, $missing]]));
    $after = testContainer($content->paths)->records()->find($kept);

    expect($answer)->toBe(['results' => [
        ['id' => $kept, 'status' => 'kept'],
        ['id' => $edited, 'status' => 'kept'],
        ['id' => $real, 'status' => 'not_sample'],
        ['id' => $missing, 'status' => 'not_found'],
    ], 'kept' => 2])
        ->and($before?->sample)->toBeTrue()
        ->and($after?->sample)->toBeFalse()
        ->and([$after?->draft, $after?->published, $after?->updatedAt, $after?->updatedBy, $after?->position])->toBe([$before?->draft, $before?->published, $before?->updatedAt, $before?->updatedBy, $before?->position])
        ->and($revisions())->toBe($history)
        ->and($logged())->toBe($changes)
        ->and(testContainer($content->paths)->records()->find($edited)?->sampleEdited)->toBeFalse()
        ->and(json(operation($content->paths, $content->session, 'samples.list'), 'models'))->toBe([['modelId' => $content->categoryModel, 'samples' => 1, 'published' => 1, 'edited' => 0, 'linked' => 0]])
        ->and(body(operation($content->paths, $content->session, 'samples.delete')))->toBe(['deleted' => 1, 'deletedAssets' => 0, 'remaining' => 0])
        ->and(sampleTexts(sampleRecords($content, $content->categoryModel), 'id'))->toEqualCanonicalizing([$kept, $edited, $real])
        ->and($left)->toBeString();
});

it('keeps samples outside development, and never marks them again when they are saved in it', function (): void {
    $content = ContentFixture::create();
    [$id] = sampleTexts(samplesOf($content, $content->categoryModel, ['count' => 1])['created'] ?? [], 'id');
    sampleEnvironment($content->paths, Environment::Production);
    $kept = operation($content->paths, $content->session, 'samples.keep', ['ids' => [$id]]);
    sampleEnvironment($content->paths, Environment::Development);
    $saved = operation($content->paths, $content->session, 'records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['name' => 'Our own category']]);

    expect(json($kept, 'kept'))->toBe(1)
        ->and(json($saved, 'record.sample'))->toBeFalse();
});

it('leaves the sample files that kept records use, until they stop using them', function (): void {
    $content = ContentFixture::create();
    $content->addField($content->categoryModel, ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover']);
    $used = jsonText(MediaFiles::create($content->paths, $content->session, 'Harbour.jpg', MediaFiles::jpeg(), ['sample' => true]), 'asset.id');
    $unused = jsonText(MediaFiles::create($content->paths, $content->session, 'Hills.png', MediaFiles::png(), ['sample' => true]), 'asset.id');
    $create = static fn(string $name, string $cover): string => jsonText(operation($content->paths, $content->session, 'records.create', ['modelId' => $content->categoryModel, 'values' => ['name' => $name, 'cover' => $cover], 'sample' => true, 'publish' => true]), 'record.id');
    $kept = $create('Culture', $used);
    $create('Sport', $used);
    $create('Food', $unused);
    operation($content->paths, $content->session, 'samples.keep', ['ids' => [$kept]]);
    $first = body(operation($content->paths, $content->session, 'samples.delete'));
    $left = sampleTexts(sampleAssets($content), 'id');
    operation($content->paths, $content->session, 'records.update', ['id' => $kept, 'version' => versionOf($content->paths, $kept), 'values' => ['cover' => null], 'publish' => true]);
    $second = body(operation($content->paths, $content->session, 'samples.delete'));

    expect($first)->toBe(['deleted' => 2, 'deletedAssets' => 1, 'remaining' => 0])
        ->and($left)->toBe([$used])
        ->and($second)->toBe(['deleted' => 0, 'deletedAssets' => 1, 'remaining' => 0])
        ->and(testContainer($content->paths)->records()->find($kept))->not->toBeNull();
});

it('keeps no sample when one is of a model the person may not edit', function (): void {
    $content = ContentFixture::create();
    [$category] = sampleTexts(samplesOf($content, $content->categoryModel, ['count' => 1])['created'] ?? [], 'id');
    [$page] = sampleTexts(samplesOf($content, $content->pageModel)['created'] ?? [], 'id');
    [$hidden] = sampleTexts(samplesOf($content, $content->newsModel, ['count' => 1])['created'] ?? [], 'id');
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', ['name' => 'Writer', 'permissions' => ['content.manage'], 'scope' => [
        'models' => [['modelId' => $content->categoryModel, 'actions' => ['read', 'edit']], ['modelId' => $content->pageModel, 'actions' => ['read', 'publish', 'delete']]],
        'locales' => null,
    ]]), 'role.id');
    createUser($content->paths, $role, 'grace@example.com');
    $writer = signIn($content->paths, 'grace@example.com');
    $refused = operation($content->paths, $writer, 'samples.keep', ['ids' => [$category, $page]]);
    $stillSample = testContainer($content->paths)->records()->find($category)?->sample;
    $kept = operation($content->paths, $writer, 'samples.keep', ['ids' => [$category, $hidden]]);

    expect($refused->getStatusCode())->toBe(403)
        ->and(json($refused, 'reason'))->toBe('forbidden')
        ->and($stillSample)->toBeTrue()
        ->and(json($kept, 'results'))->toBe([['id' => $category, 'status' => 'kept'], ['id' => $hidden, 'status' => 'not_found']])
        ->and(testContainer($content->paths)->records()->find($hidden)?->sample)->toBeTrue();
});

it('checks the input of samples.keep', function (): void {
    $content = ContentFixture::create();
    $ids = array_map(static fn(int $index): string => sprintf('00000000-0000-7000-8000-%012d', $index), range(1, KeepSamples::MAXIMUM + 1));
    $errors = static fn(mixed $input): mixed => json(operation($content->paths, $content->session, 'samples.keep', ['ids' => $input]), 'errors');

    expect($errors(null))->toBe(['ids' => 'required'])
        ->and($errors([]))->toBe(['ids' => 'invalid'])
        ->and($errors(['nope']))->toBe(['ids' => 'invalid'])
        ->and($errors($ids))->toBe(['ids' => 'too_many']);
});

it('converts the sample records of a model or of all into real content, and leaves the rest', function (): void {
    $content = ContentFixture::create();
    samplesOf($content, $content->newsModel, ['count' => 3]);
    samplesOf($content, $content->categoryModel, ['count' => 2]);
    $samples = static fn(string $model): array => array_values(array_filter(
        sampleRecords($content, $model),
        static fn(array $record): bool => ($record['sample'] ?? false) === true,
    ));

    // News links to categories, so more category samples are made for them.
    $categories = count($samples($content->categoryModel));
    $ofNews = operation($content->paths, $content->session, 'samples.keepAll', ['modelId' => $content->newsModel]);

    expect(body($ofNews))->toBe(['kept' => 3, 'remaining' => 0])
        ->and($samples($content->newsModel))->toBe([])
        ->and(sampleRecords($content, $content->newsModel))->toHaveCount(3)
        ->and($samples($content->categoryModel))->toHaveCount($categories);

    $all = operation($content->paths, $content->session, 'samples.keepAll');
    $deleted = operation($content->paths, $content->session, 'samples.delete');

    expect(body($all))->toBe(['kept' => $categories, 'remaining' => 0])
        ->and(body($deleted))->toBe(['deleted' => 0, 'deletedAssets' => 0, 'remaining' => 0])
        ->and(sampleRecords($content, $content->categoryModel))->toHaveCount($categories)
        ->and(json(operation($content->paths, $content->session, 'samples.list'), 'models'))->toBe([])
        ->and(json(operation($content->paths, $content->session, 'samples.keepAll', ['modelId' => 'm_missing00000']), 'status'))->toBe(404)
        ->and(json(operation($content->paths, $content->session, 'samples.keepAll', ['modelId' => 'nope']), 'errors'))->toBe(['modelId' => 'invalid']);
});

it('converts samples in batches that fit a shared host', function (): void {
    $content = ContentFixture::create();
    samplesOf($content, $content->categoryModel, ['count' => GenerateSamples::MAXIMUM]);
    samplesOf($content, $content->categoryModel, ['count' => GenerateSamples::MAXIMUM]);
    samplesOf($content, $content->categoryModel, ['count' => 2]);

    $first = operation($content->paths, $content->session, 'samples.keepAll');
    $second = operation($content->paths, $content->session, 'samples.keepAll');

    expect(body($first))->toBe(['kept' => KeepAllSamples::BATCH, 'remaining' => 2])
        ->and(body($second))->toBe(['kept' => 2, 'remaining' => 0]);
});

it('converts samples only for those who manage the schema and may edit the records', function (): void {
    $content = ContentFixture::create();
    samplesOf($content, $content->categoryModel, ['count' => 2]);
    createUser($content->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($content->paths, 'grace@example.com');
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', ['name' => 'Structure', 'permissions' => ['schema.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    createUser($content->paths, $role, 'ada2@example.com');
    $structure = signIn($content->paths, 'ada2@example.com');
    $denied = operation($content->paths, $structure, 'samples.keepAll');

    expect(operation($content->paths, $editor, 'samples.keepAll')->getStatusCode())->toBe(403)
        ->and($denied->getStatusCode())->toBe(403)
        ->and(json($denied, 'reason'))->toBe('forbidden')
        ->and(json(operation($content->paths, $content->session, 'samples.list'), 'models.0.samples'))->toBe(2);
});

it('shows in the log the samples kept only to roles that read every record kept', function (): void {
    $content = ContentFixture::create();
    [$category] = sampleTexts(samplesOf($content, $content->categoryModel, ['count' => 1])['created'] ?? [], 'id');
    [$news] = sampleTexts(samplesOf($content, $content->newsModel, ['count' => 1])['created'] ?? [], 'id');
    operation($content->paths, $content->session, 'samples.keep', ['ids' => [$category]]);
    operation($content->paths, $content->session, 'samples.keep', ['ids' => [$news]]);
    $role = jsonText(operation($content->paths, $content->session, 'roles.create', [
        'name' => 'Auditors',
        'permissions' => ['content.manage', 'operations.view'],
        'scope' => ['models' => [['modelId' => $content->categoryModel, 'actions' => ['read']]], 'locales' => null],
    ]), 'role.id');
    createUser($content->paths, $role, 'grace@example.com');
    $entries = (array) json(operation($content->paths, signIn($content->paths, 'grace@example.com'), 'operations.list', ['limit' => 100]), 'entries');
    $kept = array_values(array_filter($entries, static fn(mixed $entry): bool => is_array($entry) && $entry['operation'] === 'samples.keep'));

    expect($kept)->toHaveCount(1)
        ->and($kept[0]['input'])->toBeNull();
});
