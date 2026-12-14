<?php

declare(strict_types=1);

use Croon\Tests\Support\BooleanConditions;
use Croon\Tests\Support\ContentFixture;
use Symfony\Component\HttpFoundation\Response;

/**
 * The fixture's content, with an interpreter of conditions on boolean
 * fields, and news with `summary`, a required text of at least five
 * characters shown while `featured` is on.
 *
 * @return array{0: ContentFixture, 1: string}
 */
function conditionsContent(): array
{
    testPackages([new BooleanConditions()]);
    $content = ContentFixture::create();
    $summary = $content->addField($content->newsModel, [
        'apiKey' => 'summary',
        'type' => 'text',
        'label' => 'Summary',
        'required' => true,
        'validations' => ['length' => ['min' => 5]],
        'condition' => ['field' => $content->fields['featured'], 'values' => [true]],
    ]);

    return [$content, $summary];
}

/**
 * @param  array<string, mixed>  $values
 */
function conditionsNews(ContentFixture $content, array $values): Response
{
    return operation($content->paths, $content->session, 'records.create', ['modelId' => $content->newsModel, 'values' => ['title' => ['ca' => 'Hola', 'en' => 'Hello']] + $values]);
}

function conditionsPublish(ContentFixture $content, Response $created): Response
{
    return operation($content->paths, $content->session, 'records.publish', ['id' => json($created, 'record.id')]);
}

it('stores a field condition and removes it with null', function (): void {
    [$content, $summary] = conditionsContent();
    $condition = ['field' => $content->fields['featured'], 'values' => [true]];
    $removed = operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $summary, 'condition' => null]);
    $schemaFile = (string) file_get_contents($content->paths->schema() . '/models/news.json');

    expect(json($removed, 'field'))->not->toHaveKey('condition')
        ->and($schemaFile)->not->toContain('"condition"')
        ->and(json(operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $summary, 'condition' => $condition]), 'field.condition'))->toBe($condition);
});

it('refuses conditions that cannot hold, with the interpreter errors', function (): void {
    [$content] = conditionsContent();
    $field = static fn(array $condition): mixed => json(operation($content->paths, $content->session, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => 'extra', 'type' => 'text', 'label' => 'Extra', 'condition' => $condition]), 'errors');

    expect($field(['field' => 'f_missing00000', 'values' => [true]]))->toBe(['condition.field' => 'invalid_reference'])
        ->and($field(['field' => $content->fields['price'], 'values' => [true]]))->toBe(['condition.field' => 'unsupported'])
        ->and($field(['field' => $content->fields['featured'], 'values' => ['yes']]))->toBe(['condition.values.0' => 'not_allowed'])
        ->and($field(['field' => $content->fields['featured'], 'values' => []]))->toBe(['condition.values' => 'invalid']);
});

it('refuses a change that breaks a condition on the condition it breaks', function (): void {
    [$content] = conditionsContent();
    $translated = operation($content->paths, $content->session, 'fields.update', ['modelId' => $content->newsModel, 'id' => $content->fields['featured'], 'localized' => true]);

    expect(json($translated, 'errors'))->toBe(['models.news.fields.summary.condition' => 'not_localized']);
});

it('removes the conditions naming a field when it is deleted', function (): void {
    [$content] = conditionsContent();
    $deleted = operation($content->paths, $content->session, 'fields.delete', ['modelId' => $content->newsModel, 'id' => $content->fields['featured']]);

    expect($deleted->getStatusCode())->toBe(200)
        ->and((string) file_get_contents($content->paths->schema() . '/models/news.json'))->not->toContain('"condition"');
});

it('shows groups under a condition, never tabs', function (): void {
    [$content, $summary] = conditionsContent();
    $fields = [$content->fields['title'], $content->fields['price'], $content->fields['featured'], $content->fields['tags'], $content->fields['category'], $content->fields['body']];
    $condition = ['field' => $content->fields['featured'], 'values' => [true]];
    $layout = static fn(string $kind): Response => operation($content->paths, $content->session, 'models.update', ['id' => $content->newsModel, 'layout' => [
        ...($kind === 'group' ? $fields : []),
        ['kind' => $kind, 'label' => 'More', 'condition' => $condition, 'items' => $kind === 'group' ? [$summary] : [...$fields, $summary]],
    ]]);
    $group = $layout('group');

    expect(json($layout('tab'), 'errors'))->toBe(['layout.0.condition' => 'unknown'])
        ->and($group->getStatusCode())->toBe(200)
        ->and(json($group, 'model.layout.6.condition'))->toBe($condition);
});

it('neither requires nor validates a hidden field, but checks its type', function (): void {
    [$content] = conditionsContent();
    $hidden = conditionsNews($content, ['featured' => false, 'summary' => 'abc']);
    $shown = conditionsNews($content, ['featured' => true, 'summary' => 'abc']);
    $wrongType = conditionsNews($content, ['summary' => ['abc']]);
    $missing = conditionsNews($content, ['featured' => true]);

    expect($hidden->getStatusCode())->toBe(200)
        ->and(json($hidden, 'record.draft.summary'))->toBe('abc')
        ->and(conditionsPublish($content, $hidden)->getStatusCode())->toBe(200)
        ->and(json($shown, 'errors'))->toBe(['summary' => 'too_short'])
        ->and(json($wrongType, 'errors'))->toBe(['summary' => 'invalid'])
        ->and(json(conditionsPublish($content, $missing), 'errors'))->toBe(['summary' => 'required']);
});

it('works out visibility with the values sent in the same change', function (): void {
    [$content] = conditionsContent();
    $created = conditionsNews($content, ['featured' => true, 'summary' => 'A summary']);
    $update = static fn(array $values): Response => operation($content->paths, $content->session, 'records.update', ['id' => json($created, 'record.id'), 'version' => versionOf($content->paths, jsonText($created, 'record.id')), 'values' => $values]);

    expect(json($update(['featured' => false, 'summary' => 'abc']), 'record.draft.summary'))->toBe('abc')
        ->and(json($update(['featured' => true]), 'record.draft.summary'))->toBe('abc')
        ->and(json(conditionsPublish($content, $created), 'record.status'))->toBe('published');
});

it('serves a hidden field as empty to sites', function (): void {
    [$content] = conditionsContent();
    $token = $content->contentToken();
    $hidden = jsonText(conditionsPublish($content, conditionsNews($content, ['featured' => false, 'summary' => 'A summary'])), 'record.id');
    $shown = jsonText(conditionsPublish($content, conditionsNews($content, ['featured' => true, 'summary' => 'A summary'])), 'record.id');

    expect(json($content->get("/api/content/news/{$hidden}", $token), 'data.summary'))->toBeNull()
        ->and(json($content->get("/api/content/news/{$shown}", $token), 'data.summary'))->toBe('A summary');
});

it('works out translated fields in each language', function (): void {
    [$content] = conditionsContent();
    $visible = $content->addField($content->newsModel, ['apiKey' => 'visible', 'type' => 'boolean', 'label' => 'Visible', 'localized' => true]);
    $content->addField($content->newsModel, ['apiKey' => 'caption', 'type' => 'text', 'label' => 'Caption', 'localized' => true, 'required' => true, 'condition' => ['field' => $visible, 'values' => [true]]]);
    $created = conditionsNews($content, ['visible' => ['ca' => true, 'en' => false], 'caption' => ['en' => 'Hidden']]);
    $published = conditionsPublish($content, conditionsNews($content, ['visible' => ['en' => true], 'caption' => ['en' => 'Shown']]));
    $token = $content->contentToken();

    expect(json(conditionsPublish($content, $created), 'errors'))->toBe(['caption.ca' => 'required'])
        ->and(json($content->get('/api/content/news/' . jsonText($published, 'record.id') . '?locale=en', $token), 'data.caption'))->toBe('Shown')
        ->and(json($content->get('/api/content/news/' . jsonText($published, 'record.id') . '?locale=ca', $token), 'data.caption'))->toBeNull();
});

it('hides fields inside blocks by the block values', function (): void {
    [$content] = conditionsContent();
    $quote = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote']), 'model.id');
    assert(is_string($quote));
    $credited = $content->addField($quote, ['apiKey' => 'credited', 'type' => 'boolean', 'label' => 'Credited']);
    $content->addField($quote, ['apiKey' => 'author', 'type' => 'text', 'label' => 'Author', 'required' => true, 'validations' => ['length' => ['min' => 3]], 'condition' => ['field' => $credited, 'values' => [true]]]);
    $content->addField($content->newsModel, ['apiKey' => 'quotes', 'type' => 'blocks', 'label' => 'Quotes', 'settings' => ['models' => [$quote]]]);
    $quotes = static fn(array $values): array => ['quotes' => [['type' => 'quote', 'values' => $values]]];
    $hidden = conditionsNews($content, $quotes(['credited' => false, 'author' => 'Al']));
    $published = conditionsPublish($content, $hidden);

    expect($hidden->getStatusCode())->toBe(200)
        ->and($published->getStatusCode())->toBe(200)
        ->and(json(conditionsNews($content, $quotes(['credited' => true, 'author' => 'Al'])), 'errors'))->toBe(['quotes.0.author' => 'too_short'])
        ->and(json(conditionsPublish($content, conditionsNews($content, $quotes(['credited' => true]))), 'errors'))->toBe(['quotes.0.author' => 'required'])
        ->and(json($content->get('/api/content/news/' . jsonText($hidden, 'record.id'), $content->contentToken()), 'data.quotes.0.author'))->toBeNull();
});

it('types a field values can hide without its required note', function (): void {
    [$content] = conditionsContent();
    $types = jsonText(operation($content->paths, $content->session, 'schema.types'), 'typescript');

    expect($types)->toContain("  /** Summary. */\n  summary: string | null")
        ->and($types)->toContain('/** Title. Required. Translated. */');
});

it('reads no condition without an interpreter: every field shows and is checked', function (): void {
    [$content] = conditionsContent();
    testPackages([]);
    $created = conditionsNews($content, ['featured' => false]);
    $token = $content->contentToken();
    $stored = conditionsNews($content, ['featured' => false, 'summary' => 'A summary']);
    conditionsPublish($content, $stored);

    expect(json(conditionsPublish($content, $created), 'errors'))->toBe(['summary' => 'required'])
        ->and(json(conditionsNews($content, ['summary' => 'abc']), 'errors'))->toBe(['summary' => 'too_short'])
        ->and(json($content->get('/api/content/news/' . jsonText($stored, 'record.id'), $token), 'data.summary'))->toBe('A summary')
        ->and(jsonText(operation($content->paths, $content->session, 'schema.types'), 'typescript'))->toContain('/** Summary. Required. */')
        ->and(json(operation($content->paths, $content->session, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => 'extra', 'type' => 'text', 'label' => 'Extra', 'condition' => ['field' => $content->fields['price'], 'values' => ['x']]]), 'field.condition.values'))->toBe(['x']);
});

it('refuses turning a controlling field translated before any record changes', function (): void {
    [$content] = conditionsContent();
    $id = jsonText(conditionsNews($content, ['featured' => true, 'summary' => 'A summary']), 'record.id');
    $started = operation($content->paths, $content->session, 'fields.convert', ['modelId' => $content->newsModel, 'id' => $content->fields['featured'], 'localized' => true]);
    $record = operation($content->paths, $content->session, 'records.get', ['id' => $id]);

    expect($started->getStatusCode())->toBe(422)
        ->and(json($started, 'errors'))->toBe(['models.news.fields.summary.condition' => 'not_localized'])
        ->and(json($record, 'record.draft.featured'))->toBeTrue()
        ->and(json(operation($content->paths, $content->session, 'jobs.list'), 'jobs'))->toBe([]);
});

it('lets incomplete drafts leave a hidden field unfinished when publishing', function (): void {
    [$content] = conditionsContent();
    operation($content->paths, $content->session, 'models.update', ['id' => $content->newsModel, 'incompleteDrafts' => true]);
    $hidden = conditionsNews($content, ['featured' => false, 'summary' => 'abc']);
    $shown = conditionsNews($content, ['featured' => true, 'summary' => 'abc']);

    expect($shown->getStatusCode())->toBe(200)
        ->and(json(conditionsPublish($content, $shown), 'errors'))->toBe(['summary' => 'too_short'])
        ->and(json(conditionsPublish($content, $hidden), 'record.status'))->toBe('published');
});

it('leaves a hidden translated field out of the languages a record lacks', function (): void {
    [$content] = conditionsContent();
    $visible = $content->addField($content->newsModel, ['apiKey' => 'visible', 'type' => 'boolean', 'label' => 'Visible', 'localized' => true]);
    $content->addField($content->newsModel, ['apiKey' => 'caption', 'type' => 'text', 'label' => 'Caption', 'localized' => true, 'required' => true, 'condition' => ['field' => $visible, 'values' => [true]]]);
    $title = ['ca' => 'Hola', 'en' => 'Hello', 'es' => 'Hola'];
    $content->record($content->newsModel, ['title' => $title, 'visible' => ['es' => false]]);
    $lacking = $content->record($content->newsModel, ['title' => $title, 'visible' => ['es' => true]]);
    $checked = operation($content->paths, $content->session, 'locales.check', ['code' => 'es']);

    expect(json($checked, 'total'))->toBe(1)
        ->and(json($checked, 'models.0.samples'))->toBe([$lacking]);
});

it('does not count records whose new required field is hidden when applying a schema', function (): void {
    [$content] = conditionsContent();
    $content->addField($content->newsModel, ['apiKey' => 'notes', 'type' => 'text', 'label' => 'Notes', 'condition' => ['field' => $content->fields['featured'], 'values' => [true]]]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'featured' => false]);
    $content->record($content->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello'], 'featured' => true, 'summary' => 'A summary']);
    $file = $content->paths->schema('models/news.json');
    $data = (array) json_decode((string) file_get_contents($file), true, 64, JSON_THROW_ON_ERROR);
    $data['fields'] = array_map(static fn(mixed $field): mixed => is_array($field) && $field['apiKey'] === 'notes' ? ['required' => true] + $field : $field, (array) $data['fields']);
    file_put_contents($file, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    $job = operation($content->paths, $content->session, 'schema.apply', ['hash' => jsonText(operation($content->paths, $content->session, 'schema.changes'), 'hash')]);

    for ($run = 0; $run < 20 && json($job, 'job.state') === 'checking'; $run++) {
        $job = operation($content->paths, $content->session, 'jobs.run', ['id' => jsonText($job, 'job.id')]);
    }

    expect(json($job, 'job.state'))->toBe('checked')
        ->and(json($job, 'job.report.invalid.count'))->toBe(1)
        ->and(json($job, 'job.report.invalid.models.0.fields'))->toBe(['notes' => 1]);
});

it('hides the fields of a group under a condition', function (): void {
    [$content, $summary] = conditionsContent();
    $extra = $content->addField($content->newsModel, ['apiKey' => 'extra', 'type' => 'text', 'label' => 'Extra', 'required' => true]);
    $fields = [...array_map(static fn(string $apiKey): string => $content->fields[$apiKey], ['title', 'price', 'featured', 'tags', 'category', 'body']), $summary];
    $grouped = operation($content->paths, $content->session, 'models.update', ['id' => $content->newsModel, 'layout' => [
        ...$fields,
        ['kind' => 'group', 'label' => 'Featured', 'condition' => ['field' => $content->fields['featured'], 'values' => [true]], 'items' => [$extra]],
    ]]);
    $hidden = conditionsNews($content, ['featured' => false]);

    expect($grouped->getStatusCode())->toBe(200)
        ->and(json(conditionsPublish($content, $hidden), 'record.status'))->toBe('published')
        ->and(json(conditionsPublish($content, conditionsNews($content, ['featured' => true, 'summary' => 'A summary'])), 'errors'))->toBe(['extra' => 'required'])
        ->and(json($content->get('/api/content/news/' . jsonText($hidden, 'record.id'), $content->contentToken()), 'data.extra'))->toBeNull();
});

it('serves a hidden SEO field as an empty one', function (): void {
    [$content] = conditionsContent();
    $content->addField($content->newsModel, ['apiKey' => 'seo', 'type' => 'seo', 'label' => 'SEO', 'condition' => ['field' => $content->fields['featured'], 'values' => [true]]]);
    $token = $content->contentToken();
    $seo = static fn(bool $featured): string => (string) json_encode(json($content->get('/api/content/news/' . jsonText(conditionsPublish($content, conditionsNews($content, ['featured' => $featured, 'summary' => 'A summary', 'seo' => ['title' => 'Secret title']])), 'record.id'), $token), 'data.seo'));

    expect($seo(true))->toContain('Secret title')
        ->and($seo(false))->not->toContain('Secret title');
});

it('lets incomplete drafts leave a hidden field inside blocks unfinished', function (): void {
    [$content] = conditionsContent();
    operation($content->paths, $content->session, 'models.update', ['id' => $content->newsModel, 'incompleteDrafts' => true]);
    $quote = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'quote', 'kind' => 'block', 'label' => 'Quote']), 'model.id');
    $credited = $content->addField($quote, ['apiKey' => 'credited', 'type' => 'boolean', 'label' => 'Credited']);
    $content->addField($quote, ['apiKey' => 'author', 'type' => 'text', 'label' => 'Author', 'validations' => ['length' => ['min' => 3]], 'condition' => ['field' => $credited, 'values' => [true]]]);
    $content->addField($content->newsModel, ['apiKey' => 'quotes', 'type' => 'blocks', 'label' => 'Quotes', 'settings' => ['models' => [$quote]]]);
    $news = static fn(bool $credited): Response => conditionsNews($content, ['quotes' => [['type' => 'quote', 'values' => ['credited' => $credited, 'author' => 'Al']]]]);

    expect(json(conditionsPublish($content, $news(true)), 'errors'))->toBe(['quotes.0.author' => 'too_short'])
        ->and(json(conditionsPublish($content, $news(false)), 'record.status'))->toBe('published');
});
