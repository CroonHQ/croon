<?php

declare(strict_types=1);

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\SchemaEditing;
use Croon\Container;
use Croon\Database\Migrations\CreateJobsTable;
use Croon\Jobs\Job;
use Croon\Jobs\JobState;
use Croon\Operations\OperationConflict;
use Croon\Support\Uuid;
use Croon\Tests\Support\ContentFixture;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * Starts converting a field and returns the job ID.
 *
 * @param  array<string, mixed>  $settings
 */
function startConversion(ContentFixture $fixture, string $modelId, string $fieldId, string $type, array $settings = []): string
{
    $response = operation($fixture->paths, $fixture->session, 'fields.convert', ['modelId' => $modelId, 'id' => $fieldId, 'type' => $type, 'settings' => $settings]);
    $id = json($response, 'job.id');

    return is_string($id) ? $id : throw new LogicException('fields.convert failed: ' . $response->getContent());
}

/**
 * Runs a job's batches until it stops running, as the panel does.
 */
function runJob(ContentFixture $fixture, string $jobId): Response
{
    for ($batch = 0; $batch < 50; $batch++) {
        $response = operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $jobId]);

        if (! in_array(json($response, 'job.state'), ['checking', 'converting'], true) || json($response, 'job.error') !== null) {
            return $response;
        }
    }

    throw new LogicException('The job never stopped.');
}

/**
 * Checks and converts a field, returning the finished job.
 *
 * @param  array<string, mixed>  $settings
 */
function convertField(ContentFixture $fixture, string $modelId, string $fieldId, string $type, array $settings = []): Response
{
    $job = startConversion($fixture, $modelId, $fieldId, $type, $settings);
    runJob($fixture, $job);
    $confirmed = operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);

    if ($confirmed->getStatusCode() !== 200) {
        throw new LogicException('jobs.confirm failed: ' . $confirmed->getContent());
    }

    return runJob($fixture, $job);
}

/**
 * Writes the installation's config.php again with `$editing`.
 */
function setSchemaEditing(ContentFixture $fixture, SchemaEditing $editing): void
{
    $file = new ConfigFile($fixture->paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $config->environment, $editing, $config->secret, $config->database));
}

/**
 * Stored values of a record, by field ID.
 *
 * @return array{draft: mixed, published: mixed}
 */
function storedValues(ContentFixture $fixture, string $recordId, string $fieldId): array
{
    $record = (new Container($fixture->paths))->records()->find($recordId) ?? throw new LogicException('No record.');

    return ['draft' => $record->draft[$fieldId] ?? null, 'published' => $record->published === null ? null : ($record->published[$fieldId] ?? null)];
}

it('checks, confirms, and converts a translated field in both versions', function (): void {
    $fixture = ContentFixture::create();
    $morning = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Bon dia', 'en' => 'good-morning']]);
    operation($fixture->paths, $fixture->session, 'records.update', ['id' => $morning, 'version' => versionOf($fixture->paths, $morning), 'values' => ['title' => ['ca' => 'Bona nit']]]);
    $kept = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'hola']], publish: false);
    $fixture->record($fixture->newsModel, ['price' => 3], publish: false);

    $started = operation($fixture->paths, $fixture->session, 'fields.convert', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['title'], 'type' => 'slug']);

    expect($started->getStatusCode())->toBe(200)
        ->and(json($started, 'job.state'))->toBe('checking')
        ->and(json($started, 'job.kind'))->toBe('fields.convert')
        ->and(json($started, 'job.progress'))->toBe(['processed' => 0, 'total' => 3])
        ->and(json($started, 'job.report.schema.validations'))->toBe([]);

    $jobId = is_string(json($started, 'job.id')) ? (string) json($started, 'job.id') : throw new LogicException('No job.');
    $checked = runJob($fixture, $jobId);

    expect(json($checked, 'job.state'))->toBe('checked')
        ->and(json($checked, 'job.progress'))->toBe(['processed' => 3, 'total' => 3])
        ->and(json($checked, 'job.report.records.changed'))->toBe(['count' => 1, 'samples' => [$morning]])
        ->and(json($checked, 'job.report.records.kept'))->toBe(['count' => 1, 'samples' => [$kept]])
        ->and(json($checked, 'job.report.records.cleared.count'))->toBe(0)
        ->and(storedValues($fixture, $morning, $fixture->fields['title'])['draft'])->toBe(['ca' => 'Bona nit', 'en' => 'good-morning']);

    $confirmed = operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $jobId]);
    expect(json($confirmed, 'job.state'))->toBe('converting');

    $done = runJob($fixture, $jobId);
    $schema = operation($fixture->paths, $fixture->session, 'schema.get');
    $record = operation($fixture->paths, $fixture->session, 'records.get', ['id' => $morning]);
    $filtered = $fixture->get('/api/content/news?filter[title]=bon-dia', $fixture->contentToken());

    expect(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.converted'))->toBe(['kept' => 1, 'changed' => 1, 'cleared' => 0])
        ->and(json($schema, 'models.2.fields.0.type'))->toBe('slug')
        ->and(json($schema, 'models.2.fields.0.id'))->toBe($fixture->fields['title'])
        ->and(json($schema, 'models.2.fields.0.localized'))->toBeTrue()
        ->and(json($schema, 'converting'))->toBe([])
        ->and(json($record, 'record.draft.title'))->toBe(['ca' => 'bona-nit', 'en' => 'good-morning'])
        ->and(json($record, 'record.published.title'))->toBe(['ca' => 'bon-dia', 'en' => 'good-morning'])
        ->and(json($record, 'record.status'))->toBe('changed')
        ->and(json($filtered, 'data.0.id'))->toBe($morning);

    $log = array_filter(array_column((array) json(operation($fixture->paths, $fixture->session, 'operations.list'), 'entries'), 'operation'), is_string(...));

    expect(array_count_values($log))->toMatchArray(['fields.convert' => 1, 'jobs.confirm' => 1, 'jobs.run' => 1]);
});

it('shows the values before and after of the first records it rewrites, only to who may read the model', function (): void {
    $fixture = ContentFixture::create();
    $lines = $fixture->record($fixture->newsModel, ['body' => "Line one\nLine two"], publish: false);
    $fixture->record($fixture->newsModel, ['body' => 'One line'], publish: false);
    $job = startConversion($fixture, $fixture->newsModel, $fixture->fields['body'], 'text');
    $schemaOnly = jsonText(operation($fixture->paths, $fixture->session, 'roles.create', ['name' => 'Schema only', 'permissions' => ['schema.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    $scoped = jsonText(operation($fixture->paths, $fixture->session, 'roles.create', [
        'name' => 'Categories',
        'permissions' => ['schema.manage', 'content.manage'],
        'scope' => ['models' => [['modelId' => $fixture->categoryModel, 'actions' => ['read']]], 'locales' => null],
    ]), 'role.id');
    createUser($fixture->paths, $schemaOnly, 'grace@example.com');
    createUser($fixture->paths, $scoped, 'carl@example.com');

    $checked = runJob($fixture, $job);
    $report = static fn(string $email, string $operation): mixed => json(operation($fixture->paths, signIn($fixture->paths, $email), $operation, $operation === 'jobs.get' ? ['id' => $job] : []), $operation === 'jobs.get' ? 'job.report' : 'jobs.0.report');

    // Only the rewritten record is an example: the other keeps its value.
    expect(json($checked, 'job.report.examples'))->toBe([['id' => $lines, 'from' => "Line one\nLine two", 'to' => 'Line one Line two']])
        ->and($report('grace@example.com', 'jobs.get'))->not->toHaveKey('examples')
        ->and($report('carl@example.com', 'jobs.get'))->not->toHaveKey('examples')
        ->and($report('carl@example.com', 'jobs.get'))->toHaveKey('records')
        ->and(json_encode($report('carl@example.com', 'jobs.list')))->not->toContain('Line one');
});

it('leaves a record taken off the site out of pending changes when it converts a field', function (): void {
    $fixture = ContentFixture::create();
    $unpublished = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Bon dia', 'en' => 'Good morning']]);
    $never = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Bona nit', 'en' => 'Good night']], publish: false);
    operation($fixture->paths, $fixture->session, 'records.unpublish', ['id' => $unpublished]);

    convertField($fixture, $fixture->newsModel, $fixture->fields['title'], 'slug');

    expect(json(operation($fixture->paths, $fixture->session, 'records.get', ['id' => $unpublished]), 'record.draft.title.ca'))->toBe('bon-dia')
        ->and(array_column((array) json(operation($fixture->paths, $fixture->session, 'records.pending'), 'records'), 'id'))->toBe([$never]);
});

it('converts a single choice into several and keeps the options it can', function (): void {
    $fixture = ContentFixture::create();
    $options = [['value' => 'news', 'label' => 'News'], ['value' => 'blog', 'label' => 'Blog']];
    $kind = $fixture->addField($fixture->newsModel, ['apiKey' => 'kind', 'type' => 'select', 'label' => 'Kind', 'default' => 'news', 'settings' => ['options' => $options]]);
    $record = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola'], 'kind' => 'blog']);

    $done = convertField($fixture, $fixture->newsModel, $kind, 'multiSelect', ['options' => [...$options, ['value' => 'video', 'label' => 'Video']]]);
    $field = json(operation($fixture->paths, $fixture->session, 'schema.get'), 'models.2.fields.6');

    expect(json($done, 'job.state'))->toBe('done')
        ->and(storedValues($fixture, $record, $kind))->toBe(['draft' => ['blog'], 'published' => ['blog']])
        ->and($field)->toMatchArray(['type' => 'multiSelect', 'default' => ['news']])
        ->and(json($done, 'job.report.schema.editor'))->toBe(['from' => 'dropdown', 'to' => 'checkboxes']);
});

it('lists the conversions a field offers', function (): void {
    $fixture = ContentFixture::create();
    $targets = operation($fixture->paths, $fixture->session, 'fields.conversions', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['tags']]);

    expect(json($targets, 'targets'))->toBe([['type' => 'select', 'settings' => []]])
        ->and(operation($fixture->paths, $fixture->session, 'fields.convert', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['featured'], 'type' => 'text'])->getStatusCode())->toBe(422)
        ->and(json(operation($fixture->paths, $fixture->session, 'fields.convert', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['featured'], 'type' => 'text']), 'errors'))->toBe(['type' => 'not_convertible'])
        ->and(operation($fixture->paths, $fixture->session, 'fields.convert', ['modelId' => $fixture->newsModel, 'id' => 'f_missing00000', 'type' => 'text'])->getStatusCode())->toBe(404);
});

it('cancels a job only before it converts', function (): void {
    $fixture = ContentFixture::create();
    $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola']]);
    $cancel = static fn(string $id): Response => operation($fixture->paths, $fixture->session, 'jobs.cancel', ['id' => $id]);

    $checking = startConversion($fixture, $fixture->newsModel, $fixture->fields['title'], 'slug');
    $active = operation($fixture->paths, $fixture->session, 'fields.convert', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['body'], 'type' => 'text']);

    expect($active->getStatusCode())->toBe(409)
        ->and(json($active, 'reason'))->toBe('conversion_active')
        ->and(json($cancel($checking), 'job.state'))->toBe('cancelled')
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $checking]), 'job.state'))->toBe('cancelled');

    $checked = startConversion($fixture, $fixture->newsModel, $fixture->fields['title'], 'slug');
    runJob($fixture, $checked);
    expect(json($cancel($checked), 'job.state'))->toBe('cancelled');

    $converting = startConversion($fixture, $fixture->newsModel, $fixture->fields['title'], 'slug');
    runJob($fixture, $converting);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $converting]);

    expect($cancel($converting)->getStatusCode())->toBe(409)
        ->and(json($cancel($converting), 'reason'))->toBe('converting');

    runJob($fixture, $converting);

    expect(json($cancel($converting), 'reason'))->toBe('finished')
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $converting]), 'reason'))->toBe('not_checked')
        ->and(array_column((array) json(operation($fixture->paths, $fixture->session, 'jobs.list', ['modelId' => $fixture->newsModel]), 'jobs'), 'state'))
        ->toBe(['done', 'cancelled', 'cancelled']);
});

it('works in batches that resume where they stopped', function (): void {
    $fixture = ContentFixture::create();
    $container = new Container($fixture->paths);
    $schema = $container->schemaFiles()->load();
    $model = $schema->model($fixture->categoryModel) ?? throw new LogicException('No model.');

    for ($index = 0; $index < 205; $index++) {
        $container->records()->create($model, $schema, [$fixture->fields['name'] => "Category {$index}"], null, 'test');
    }

    $job = startConversion($fixture, $fixture->categoryModel, $fixture->fields['name'], 'slug');
    $first = operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);

    expect(json($first, 'job.state'))->toBe('checking')
        ->and(json($first, 'job.progress'))->toBe(['processed' => 200, 'total' => 205])
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.get', ['id' => $job]), 'job.progress.processed'))->toBe(200)
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]), 'job.state'))->toBe('checked');

    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    $converting = operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);
    $first = $container->records()->batch($fixture->categoryModel, null, 1)[0] ?? throw new LogicException('No record.');

    expect(json($converting, 'job.progress.processed'))->toBe(200)
        ->and(storedValues($fixture, $first->id, $fixture->fields['name'])['draft'])->toBe('category-0');

    // A lost checkpoint starts over: values already converted convert to themselves.
    $jobs = $container->connection()->table('jobs');
    $container->connection()->execute("UPDATE {$jobs} SET checkpoint = NULL, processed = 0 WHERE id = :id", ['id' => $job]);

    while (json(operation($fixture->paths, $fixture->session, 'jobs.get', ['id' => $job]), 'job.progress.processed') !== 205) {
        operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);
    }

    // The schema is applied by a batch of its own; a rollback after its files were written leaves the job converting.
    $before = $container->connection()->fetchAll("SELECT * FROM {$jobs} WHERE id = :id", ['id' => $job])[0] ?? [];
    $done = runJob($fixture, $job);

    expect(json($done, 'job.state'))->toBe('done')
        ->and(storedValues($fixture, $first->id, $fixture->fields['name'])['draft'])->toBe('category-0')
        ->and(json($done, 'job.report.converted.changed'))->toBe(205);

    $container->connection()->execute(
        "UPDATE {$jobs} SET state = 'converting', active_subject = subject, data = :data, revision = revision + 1 WHERE id = :id",
        ['id' => $job, 'data' => is_string($before['data'] ?? null) ? $before['data'] : '{}'],
    );

    expect(json(runJob($fixture, $job), 'job.state'))->toBe('done')
        ->and(json(operation($fixture->paths, $fixture->session, 'schema.get'), 'models.0.fields.0.type'))->toBe('slug');
});

it('never runs two batches of one job from the same copy', function (): void {
    $fixture = ContentFixture::create();
    $fixture->record($fixture->categoryModel, ['name' => 'Tech']);
    $job = startConversion($fixture, $fixture->categoryModel, $fixture->fields['name'], 'slug');
    $repository = (new Container($fixture->paths))->jobs();
    $copy = $repository->find($job) ?? throw new LogicException('No job.');
    operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);

    expect(fn(): Job => $repository->save($copy->withState(JobState::Cancelled)))
        ->toThrow(OperationConflict::class)
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.get', ['id' => $job]), 'job.state'))->toBe('checked');
});

it('refuses to confirm values that would clash in a unique field', function (): void {
    $fixture = ContentFixture::create();
    $code = $fixture->addField($fixture->categoryModel, ['apiKey' => 'code', 'type' => 'text', 'label' => 'Code', 'validations' => ['unique' => true]]);
    $first = $fixture->record($fixture->categoryModel, ['name' => 'A', 'code' => 'Hello World']);
    $second = $fixture->record($fixture->categoryModel, ['name' => 'B', 'code' => 'hello world!']);
    $job = startConversion($fixture, $fixture->categoryModel, $code, 'slug');
    $checked = runJob($fixture, $job);
    $confirmed = operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);

    expect(json($checked, 'job.report.uniqueConflicts'))->toBe(['count' => 1, 'samples' => [$second, $first]])
        ->and($confirmed->getStatusCode())->toBe(409)
        ->and(json($confirmed, 'reason'))->toBe('has_duplicates');
});

it('refuses to confirm a check that content written since may have outdated', function (): void {
    $fixture = ContentFixture::create();
    $record = $fixture->record($fixture->categoryModel, ['name' => 'Alpha']);
    $news = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola']]);
    $job = startConversion($fixture, $fixture->categoryModel, $fixture->fields['name'], 'slug');
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'records.update', ['id' => $news, 'version' => versionOf($fixture->paths, $news), 'values' => ['price' => 2]]);

    expect(json(operation($fixture->paths, $fixture->session, 'jobs.get', ['id' => $job]), 'job.stale'))->toBeFalse();

    operation($fixture->paths, $fixture->session, 'records.update', ['id' => $record, 'version' => versionOf($fixture->paths, $record), 'values' => ['name' => 'Beta']]);
    $confirmed = operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);

    expect(json(operation($fixture->paths, $fixture->session, 'jobs.get', ['id' => $job]), 'job.stale'))->toBeTrue()
        ->and($confirmed->getStatusCode())->toBe(409)
        ->and(json($confirmed, 'reason'))->toBe('stale_check');

    // Deleting a record of the model while it is being checked outdates the check too.
    operation($fixture->paths, $fixture->session, 'jobs.cancel', ['id' => $job]);
    $again = startConversion($fixture, $fixture->categoryModel, $fixture->fields['name'], 'slug');
    operation($fixture->paths, $fixture->session, 'records.delete', ['id' => $record]);

    expect(json(runJob($fixture, $again), 'job.stale'))->toBeTrue();
});

it('counts the values that will break a validation the field keeps', function (): void {
    $fixture = ContentFixture::create();
    $note = $fixture->addField($fixture->categoryModel, ['apiKey' => 'note', 'type' => 'longText', 'label' => 'Note', 'validations' => ['length' => ['max' => 12]]]);
    // The HTML markup counts towards the length.
    $long = $fixture->record($fixture->categoryModel, ['name' => 'A', 'note' => 'Hello there']);
    $fixture->record($fixture->categoryModel, ['name' => 'B', 'note' => 'Hi']);
    $checked = runJob($fixture, startConversion($fixture, $fixture->categoryModel, $note, 'longText', ['format' => 'html', 'toolbar' => []]));

    expect(json($checked, 'job.report.invalid'))->toBe(['count' => 1, 'samples' => [$long]]);
});

it('fails a conversion whose schema change became impossible, and unlocks the model', function (): void {
    $fixture = ContentFixture::create();
    $record = $fixture->record($fixture->categoryModel, ['name' => 'Tech News']);
    $job = startConversion($fixture, $fixture->categoryModel, $fixture->fields['name'], 'slug');
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    $converted = operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);

    expect(json($converted, 'job.state'))->toBe('converting')
        ->and(storedValues($fixture, $record, $fixture->fields['name'])['draft'])->toBe('tech-news');

    // The field changed by hand in its file: the last batch cannot apply the conversion.
    $file = $fixture->paths->schema('models/category.json');
    file_put_contents($file, str_replace('"label": "Name"', '"label": "Title"', (string) file_get_contents($file)));
    $failed = operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);

    expect(json($failed, 'job.state'))->toBe('failed')
        ->and(json($failed, 'job.error'))->toBe('schema_changed')
        ->and(json(operation($fixture->paths, $fixture->session, 'schema.get'), 'converting'))->toBe([])
        ->and(operation($fixture->paths, $fixture->session, 'records.update', ['id' => $record, 'version' => versionOf($fixture->paths, $record), 'values' => ['name' => 'Science']])->getStatusCode())->toBe(200)
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.cancel', ['id' => $job]), 'reason'))->toBe('finished')
        ->and(array_column((array) json(operation($fixture->paths, $fixture->session, 'operations.list'), 'entries'), 'outcome', 'operation')['jobs.run'] ?? null)->toBe('failed');
});

it('fails a conversion whose field changed while records were left', function (): void {
    $fixture = ContentFixture::create();
    $container = new Container($fixture->paths);
    $schema = $container->schemaFiles()->load();
    $model = $schema->model($fixture->categoryModel) ?? throw new LogicException('No model.');

    for ($index = 0; $index < 205; $index++) {
        $container->records()->create($model, $schema, [$fixture->fields['name'] => "Category {$index}"], null, 'test');
    }

    $job = startConversion($fixture, $fixture->categoryModel, $fixture->fields['name'], 'slug');
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);

    expect(json(operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]), 'job.progress.processed'))->toBe(200);

    $file = $fixture->paths->schema('models/category.json');
    file_put_contents($file, str_replace('"label": "Name"', '"label": "Title"', (string) file_get_contents($file)));
    $failed = operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);
    $last = $container->records()->batch($fixture->categoryModel, null, 205)[204] ?? throw new LogicException('No record.');

    expect(json($failed, 'job.state'))->toBe('failed')
        ->and(json($failed, 'job.error'))->toBe('schema_changed')
        ->and(json($failed, 'job.progress.processed'))->toBe(200)
        ->and(storedValues($fixture, $last->id, $fixture->fields['name'])['draft'])->toBe('Category 204')
        ->and(operation($fixture->paths, $fixture->session, 'records.update', ['id' => $last->id, 'version' => versionOf($fixture->paths, $last->id), 'values' => ['name' => 'Science']])->getStatusCode())->toBe(200);
});

it('waits for valid schema files to apply a converted field', function (): void {
    $fixture = ContentFixture::create();
    $fixture->record($fixture->categoryModel, ['name' => 'Tech News']);
    $job = startConversion($fixture, $fixture->categoryModel, $fixture->fields['name'], 'slug');
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);
    $file = $fixture->paths->schema('models/category.json');
    $contents = (string) file_get_contents($file);
    file_put_contents($file, '{');
    $waiting = operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);

    expect(json($waiting, 'job.state'))->toBe('converting')
        ->and(json($waiting, 'job.error'))->toBe('schema_invalid');

    file_put_contents($file, $contents);

    expect(json(runJob($fixture, $job), 'job.state'))->toBe('done');
});

it('refuses to confirm when the field changed or the structure was locked', function (): void {
    $fixture = ContentFixture::create();
    $job = startConversion($fixture, $fixture->newsModel, $fixture->fields['body'], 'text');
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'fields.update', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['body'], 'label' => 'Text']);

    expect(json(operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]), 'reason'))->toBe('schema_changed');

    operation($fixture->paths, $fixture->session, 'jobs.cancel', ['id' => $job]);
    $job = startConversion($fixture, $fixture->newsModel, $fixture->fields['body'], 'text');
    runJob($fixture, $job);
    setSchemaEditing($fixture, SchemaEditing::Locked);
    $confirmed = operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    $started = operation($fixture->paths, $fixture->session, 'fields.convert', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['price'], 'type' => 'number', 'settings' => ['integer' => true]]);

    expect($confirmed->getStatusCode())->toBe(403)
        ->and(json($confirmed, 'reason'))->toBe('schema_locked')
        ->and(json($started, 'reason'))->toBe('schema_locked');
});

it('waits for open schema editing to apply a converted field', function (): void {
    $fixture = ContentFixture::create();
    $record = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola'], 'price' => 2.5]);
    $job = startConversion($fixture, $fixture->newsModel, $fixture->fields['price'], 'number', ['integer' => true]);
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    setSchemaEditing($fixture, SchemaEditing::Locked);
    $stuck = runJob($fixture, $job);

    expect(json($stuck, 'job.state'))->toBe('converting')
        ->and(json($stuck, 'job.error'))->toBe('schema_locked')
        ->and(storedValues($fixture, $record, $fixture->fields['price'])['draft'])->toBe(3);

    setSchemaEditing($fixture, SchemaEditing::Open);

    expect(json(runJob($fixture, $job), 'job.state'))->toBe('done')
        ->and(json(operation($fixture->paths, $fixture->session, 'schema.get'), 'models.2.fields.1.settings'))->toBe(['integer' => true]);
});

it('refuses writes to the model while its values are converted', function (): void {
    $fixture = ContentFixture::create();
    $record = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola']]);
    $category = $fixture->record($fixture->categoryModel, ['name' => 'Tech']);
    $job = startConversion($fixture, $fixture->newsModel, $fixture->fields['title'], 'slug');
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    $call = static fn(string $name, array $input): Response => operation($fixture->paths, $fixture->session, $name, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));

    $refused = [
        $call('records.create', ['modelId' => $fixture->newsModel, 'values' => []]),
        $call('records.update', ['id' => $record, 'version' => versionOf($fixture->paths, $record), 'values' => ['price' => 1]]),
        $call('records.update', ['id' => $record, 'version' => versionOf($fixture->paths, $record), 'values' => ['price' => 1], 'publish' => true]),
        $call('records.create', ['modelId' => $fixture->newsModel, 'values' => [], 'publish' => true]),
        $call('records.publish', ['id' => $record]),
        $call('records.unpublish', ['id' => $record]),
        $call('records.delete', ['id' => $record]),
        $call('fields.update', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['price'], 'label' => 'Cost']),
        $call('models.update', ['id' => $fixture->newsModel, 'label' => 'Articles']),
        $call('fields.delete', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['body']]),
    ];

    expect(array_map(static fn(Response $response): array => [$response->getStatusCode(), json($response, 'reason')], $refused))
        ->toBe(array_fill(0, 10, [409, 'converting']))
        ->and($call('records.get', ['id' => $record])->getStatusCode())->toBe(200)
        ->and($call('records.update', ['id' => $category, 'version' => versionOf($fixture->paths, $category), 'values' => ['name' => 'Science']])->getStatusCode())->toBe(200)
        ->and(json($call('schema.get', []), 'converting'))->toBe([['modelId' => $fixture->newsModel, 'fieldId' => $fixture->fields['title']]]);

    runJob($fixture, $job);

    expect($call('records.update', ['id' => $record, 'version' => versionOf($fixture->paths, $record), 'values' => ['price' => 1]])->getStatusCode())->toBe(200);
});

it('lets only schema managers convert fields and run jobs', function (): void {
    $fixture = ContentFixture::create();
    $job = startConversion($fixture, $fixture->newsModel, $fixture->fields['body'], 'text');
    createUser($fixture->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($fixture->paths, 'grace@example.com');
    $secret = json(operation($fixture->paths, $fixture->session, 'tokens.create', ['name' => 'Reader', 'role' => 'developer', 'readOnly' => true]), 'secret');
    $readOnly = is_string($secret) ? $secret : throw new LogicException('No token.');

    expect(json(operation($fixture->paths, $editor, 'fields.convert', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['body'], 'type' => 'text']), 'reason'))->toBe('forbidden')
        ->and(json(operation($fixture->paths, $editor, 'jobs.run', ['id' => $job]), 'reason'))->toBe('forbidden')
        ->and(json(operation($fixture->paths, $editor, 'jobs.list'), 'reason'))->toBe('forbidden')
        ->and(json(operation($fixture->paths, $readOnly, 'jobs.run', ['id' => $job]), 'reason'))->toBe('read_only')
        ->and(operation($fixture->paths, $readOnly, 'jobs.get', ['id' => $job])->getStatusCode())->toBe(200);

    // Permission denials are logged, as for any operation.
    $refusals = array_values(array_filter(
        (array) json(operation($fixture->paths, $fixture->session, 'operations.list'), 'entries'),
        static fn(mixed $entry): bool => is_array($entry) && $entry['operation'] === 'jobs.run',
    ));

    expect(array_column($refusals, 'error'))->toBe(['read_only', 'forbidden'])
        ->and(array_column($refusals, 'outcome'))->toBe(['rejected', 'rejected']);
});

it('creates the jobs table in an installation made before it existed', function (): void {
    $fixture = ContentFixture::create();
    $connection = (new Container($fixture->paths))->connection();
    $connection->execute('DROP TABLE ' . $connection->table('jobs'));
    $connection->execute('DELETE FROM ' . $connection->table('migrations') . ' WHERE id = :id', ['id' => (new CreateJobsTable())->id()]);

    expect(operation($fixture->paths, $fixture->session, 'jobs.list')->getStatusCode())->toBe(200)
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.list'), 'jobs'))->toBe([]);
});

/**
 * A `quote` block (an `author` text) that news hold in `sections`, directly
 * and inside `columns` blocks, and the home page in a translated `intro`.
 *
 * @return array{quote: string, author: string, columns: string, items: string, sections: string, intro: string}
 */
function quoteBlocks(ContentFixture $fixture): array
{
    $model = static function (string $apiKey, string $label) use ($fixture): string {
        $id = json(operation($fixture->paths, $fixture->session, 'models.create', ['apiKey' => $apiKey, 'kind' => 'block', 'label' => $label]), 'model.id');

        return is_string($id) ? $id : throw new LogicException('No block model.');
    };
    $quote = $model('quote', 'Quote');
    $columns = $model('columns', 'Columns');
    $author = $fixture->addField($quote, ['apiKey' => 'author', 'type' => 'text', 'label' => 'Author']);

    return [
        'quote' => $quote,
        'author' => $author,
        'columns' => $columns,
        'items' => $fixture->addField($columns, ['apiKey' => 'items', 'type' => 'blocks', 'label' => 'Items', 'settings' => ['models' => [$quote]]]),
        'sections' => $fixture->addField($fixture->newsModel, ['apiKey' => 'sections', 'type' => 'blocks', 'label' => 'Sections', 'settings' => ['models' => [$quote, $columns]]]),
        'intro' => $fixture->addField($fixture->pageModel, ['apiKey' => 'intro', 'type' => 'blocks', 'label' => 'Intro', 'localized' => true, 'settings' => ['models' => [$quote]]]),
    ];
}

/**
 * The value at a dot path of stored data, such as `draft.0.values`, or null.
 */
function storedAt(mixed $data, string $path): mixed
{
    foreach (explode('.', $path) as $segment) {
        if (! is_array($data) || ! array_key_exists($segment, $data)) {
            return null;
        }

        $data = $data[$segment];
    }

    return $data;
}

it('converts a field of a block in every block that holds it, at any depth and in both versions', function (): void {
    $fixture = ContentFixture::create();
    $ids = quoteBlocks($fixture);
    $news = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'sections' => [
        ['type' => 'quote', 'values' => ['author' => 'Ada Lovelace']],
        ['type' => 'columns', 'values' => ['items' => [['type' => 'quote', 'values' => ['author' => 'Alan Turing']]]]],
    ]]);
    $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Dos', 'en' => 'Two']]);
    $home = $fixture->record($fixture->pageModel, ['intro' => ['en' => [['type' => 'quote', 'values' => ['author' => 'grace']]]]]);

    $conversions = operation($fixture->paths, $fixture->session, 'fields.conversions', ['modelId' => $ids['quote'], 'id' => $ids['author']]);
    $job = startConversion($fixture, $ids['quote'], $ids['author'], 'slug');
    $checked = runJob($fixture, $job);

    expect(json($conversions, 'targets'))->toContain(['type' => 'slug', 'settings' => []])
        ->and(json($checked, 'job.state'))->toBe('checked')
        ->and(json($checked, 'job.progress'))->toBe(['processed' => 3, 'total' => 3])
        ->and(json($checked, 'job.report.records.changed'))->toBe(['count' => 1, 'samples' => [$news]])
        ->and(json($checked, 'job.report.records.kept'))->toBe(['count' => 1, 'samples' => [$home]])
        ->and(json($checked, 'job.report.examples'))->toBe([['id' => $news, 'from' => 'Ada Lovelace', 'to' => 'ada-lovelace']]);

    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    $done = runJob($fixture, $job);
    $sections = storedValues($fixture, $news, $ids['sections']);
    $intro = storedValues($fixture, $home, $ids['intro']);
    $author = testContainer($fixture->paths)->schemaFiles()->load()->model($ids['quote'])?->field($ids['author']);

    expect(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.converted'))->toBe(['kept' => 1, 'changed' => 1, 'cleared' => 0])
        ->and(storedAt($sections, "draft.0.values.{$ids['author']}"))->toBe('ada-lovelace')
        ->and(storedAt($sections, "published.0.values.{$ids['author']}"))->toBe('ada-lovelace')
        ->and(storedAt($sections, "draft.1.values.{$ids['items']}.0.values.{$ids['author']}"))->toBe('alan-turing')
        ->and(storedAt($sections, "published.1.values.{$ids['items']}.0.values.{$ids['author']}"))->toBe('alan-turing')
        ->and(storedAt($intro, "published.en.0.values.{$ids['author']}"))->toBe('grace')
        ->and($author?->type)->toBe('slug');
});

it('goes through the records of each model that holds a block, batch by batch', function (): void {
    $fixture = ContentFixture::create();
    $ids = quoteBlocks($fixture);
    $container = new Container($fixture->paths);
    $schema = $container->schemaFiles()->load();
    $news = $schema->model($fixture->newsModel) ?? throw new LogicException('No model.');
    $fixture->record($fixture->pageModel, ['intro' => ['en' => [['type' => 'quote', 'values' => ['author' => 'Grace Hopper']]]]]);

    for ($index = 0; $index < 205; $index++) {
        $sections = [['id' => Uuid::v7(), 'type' => $ids['quote'], 'values' => [$ids['author'] => "Author {$index}"]]];
        $container->records()->create($news, $schema, [$fixture->fields['title'] => ['ca' => "Notícia {$index}", 'en' => "News {$index}"], $ids['sections'] => $sections], null, 'test');
    }

    $job = startConversion($fixture, $ids['quote'], $ids['author'], 'slug');
    $runs = [];

    do {
        $run = operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);
        $runs[] = json($run, 'job.progress.processed');
    } while (json($run, 'job.state') === 'checking');

    $checked = json(operation($fixture->paths, $fixture->session, 'jobs.get', ['id' => $job]), 'job');
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    $done = runJob($fixture, $job);
    $last = $container->records()->batch($fixture->newsModel, null, 205)[204] ?? throw new LogicException('No record.');

    expect($runs)->toBe([1, 201, 206])
        ->and(json($run, 'job.state'))->toBe('checked')
        ->and(storedAt($checked, 'progress'))->toBe(['processed' => 206, 'total' => 206])
        ->and(storedAt($checked, 'report.records.changed.count'))->toBe(206)
        ->and(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.converted.changed'))->toBe(206)
        ->and(storedAt(storedValues($fixture, $last->id, $ids['sections']), "draft.0.values.{$ids['author']}"))->toBe('author-204');
});

it('goes through a model that starts holding the block meanwhile after the one it is on', function (): void {
    $fixture = ContentFixture::create();
    $ids = quoteBlocks($fixture);
    $container = new Container($fixture->paths);
    $schema = $container->schemaFiles()->load();
    $news = $schema->model($fixture->newsModel) ?? throw new LogicException('No model.');

    for ($index = 0; $index < 205; $index++) {
        $sections = [['id' => Uuid::v7(), 'type' => $ids['quote'], 'values' => [$ids['author'] => "Author {$index}"]]];
        $container->records()->create($news, $schema, [$fixture->fields['title'] => ['ca' => "Notícia {$index}", 'en' => "News {$index}"], $ids['sections'] => $sections], null, 'test');
    }

    $job = startConversion($fixture, $ids['quote'], $ids['author'], 'slug');
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $job]);

    // Categories sort before news: they wait until news are finished, which keep their checkpoint.
    $fixture->addField($fixture->categoryModel, ['apiKey' => 'quotes', 'type' => 'blocks', 'label' => 'Quotes', 'settings' => ['models' => [$ids['quote']]]]);
    $category = $fixture->record($fixture->categoryModel, ['name' => 'Tech', 'quotes' => [['type' => 'quote', 'values' => ['author' => 'Linus Torvalds']]]]);
    $done = runJob($fixture, $job);

    expect(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.converted.changed'))->toBe(206)
        ->and(json($done, 'job.report.models'))->toContain($fixture->categoryModel, $fixture->newsModel)
        ->and(json($done, 'job.report.converted.kept'))->toBe(0)
        ->and(json($done, 'job.progress'))->toBe(['processed' => 206, 'total' => 206])
        ->and(storedAt(storedValues($fixture, $category, jsonText(operation($fixture->paths, $fixture->session, 'schema.get'), 'models.0.fields.1.id')), "draft.0.values.{$ids['author']}"))->toBe('linus-torvalds');
});

it('refuses turning translation on for a field of a block', function (): void {
    $fixture = ContentFixture::create();
    $ids = quoteBlocks($fixture);
    $started = operation($fixture->paths, $fixture->session, 'fields.convert', ['modelId' => $ids['quote'], 'id' => $ids['author'], 'localized' => true]);

    expect(json($started, 'errors'))->toBe(['localized' => 'unsupported']);
});

it('keeps a block conversion and others that go through the same records apart', function (): void {
    $fixture = ContentFixture::create();
    $ids = quoteBlocks($fixture);
    $news = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Un', 'en' => 'One'], 'sections' => [['type' => 'quote', 'values' => ['author' => 'Ada']]]]);
    $job = startConversion($fixture, $ids['quote'], $ids['author'], 'slug');
    runJob($fixture, $job);

    $other = operation($fixture->paths, $fixture->session, 'fields.convert', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['body'], 'type' => 'text']);
    $deletion = operation($fixture->paths, $fixture->session, 'models.delete', ['id' => $fixture->newsModel, 'deleteRecords' => true, 'confirm' => 'news']);
    $write = operation($fixture->paths, $fixture->session, 'records.update', ['id' => $news, 'version' => versionOf($fixture->paths, $news), 'values' => ['price' => 2]]);
    $stale = operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);

    expect(json($other, 'reason'))->toBe('conversion_active')
        ->and(json($deletion, 'reason'))->toBe('conversion_active')
        ->and(json($write, 'record.id'))->toBe($news)
        ->and(json($stale, 'reason'))->toBe('stale_check');

    operation($fixture->paths, $fixture->session, 'jobs.cancel', ['id' => $job]);
    $again = startConversion($fixture, $ids['quote'], $ids['author'], 'slug');
    runJob($fixture, $again);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $again]);
    $locked = operation($fixture->paths, $fixture->session, 'records.update', ['id' => $news, 'version' => versionOf($fixture->paths, $news), 'values' => ['price' => 3]]);
    $between = operation($fixture->paths, $fixture->session, 'fields.delete', ['modelId' => $ids['columns'], 'id' => $ids['items']]);

    expect(json($locked, 'reason'))->toBe('converting')
        ->and(json($between, 'reason'))->toBe('converting')
        ->and(json(operation($fixture->paths, $fixture->session, 'schema.get'), 'converting'))->toContain(
            ['modelId' => $ids['quote'], 'fieldId' => $ids['author']],
            ['modelId' => $fixture->newsModel, 'fieldId' => $ids['author'], 'blockId' => $ids['quote']],
        )
        ->and(json(runJob($fixture, $again), 'job.state'))->toBe('done');
});

it('answers unknown jobs, fields, and invalid filters', function (): void {
    $fixture = ContentFixture::create();
    $unknown = '019a0000-0000-7000-8000-000000000099';

    expect(operation($fixture->paths, $fixture->session, 'fields.conversions', ['modelId' => $fixture->newsModel, 'id' => 'f_missing00000'])->getStatusCode())->toBe(404)
        ->and(operation($fixture->paths, $fixture->session, 'fields.conversions', ['modelId' => 'm_missing00000', 'id' => $fixture->fields['title']])->getStatusCode())->toBe(404)
        ->and(operation($fixture->paths, $fixture->session, 'jobs.get', ['id' => $unknown])->getStatusCode())->toBe(404)
        ->and(operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => $unknown])->getStatusCode())->toBe(404)
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.run', ['id' => 'nope']), 'errors'))->toBe(['id' => 'invalid'])
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.list', ['modelId' => 'news']), 'errors'))->toBe(['modelId' => 'invalid'])
        ->and(array_filter(
            array_column((array) json(operation($fixture->paths, $fixture->session, 'operations.list'), 'entries'), 'operation'),
            static fn(mixed $name): bool => $name === 'jobs.run',
        ))->toBe([]);
});

it('locks the models a converted relation will point at', function (): void {
    $fixture = ContentFixture::create();
    $job = startConversion($fixture, $fixture->newsModel, $fixture->fields['category'], 'relations', ['models' => [$fixture->categoryModel, $fixture->pageModel]]);
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    $update = operation($fixture->paths, $fixture->session, 'models.update', ['id' => $fixture->pageModel, 'label' => 'Start']);
    $delete = operation($fixture->paths, $fixture->session, 'models.delete', ['id' => $fixture->pageModel]);

    expect([$update->getStatusCode(), json($update, 'reason')])->toBe([409, 'converting'])
        ->and([$delete->getStatusCode(), json($delete, 'reason')])->toBe([409, 'converting']);

    runJob($fixture, $job);

    expect(operation($fixture->paths, $fixture->session, 'models.update', ['id' => $fixture->pageModel, 'label' => 'Start'])->getStatusCode())->toBe(200);
});

it('takes a field out of the list columns when its new type cannot be one', function (): void {
    $fixture = ContentFixture::create();
    operation($fixture->paths, $fixture->session, 'models.update', ['id' => $fixture->categoryModel, 'listColumns' => ['fields' => [$fixture->fields['name']]]]);
    $fixture->record($fixture->categoryModel, ['name' => 'Tech']);
    convertField($fixture, $fixture->categoryModel, $fixture->fields['name'], 'longText', ['format' => 'plain']);

    expect(json(operation($fixture->paths, $fixture->session, 'schema.get'), 'models.0.listColumns.fields'))->toBe([]);
});

it('marks converted records as changed but keeps who changed them', function (): void {
    $fixture = ContentFixture::create();
    $record = $fixture->record($fixture->categoryModel, ['name' => 'Tech News']);
    $connection = (new Container($fixture->paths))->connection();
    $connection->execute('UPDATE ' . $connection->table('records') . " SET updated_at = '2020-01-01 00:00:00', updated_by = 'someone' WHERE id = :id", ['id' => $record]);
    convertField($fixture, $fixture->categoryModel, $fixture->fields['name'], 'slug');
    $row = $connection->fetchAll('SELECT updated_at, updated_by FROM ' . $connection->table('records') . ' WHERE id = :id', ['id' => $record])[0] ?? [];

    expect($row['updated_by'] ?? null)->toBe('someone')
        ->and($row['updated_at'] ?? null)->not->toBe('2020-01-01 00:00:00');
});

/**
 * Starts turning translation of a field on or off and returns the job ID.
 *
 * @param  array<string, mixed>  $options  `fromLocale` or `copyToAll`
 */
function startTranslation(ContentFixture $fixture, string $modelId, string $fieldId, bool $localized, array $options = []): string
{
    $response = operation($fixture->paths, $fixture->session, 'fields.convert', ['modelId' => $modelId, 'id' => $fieldId, 'localized' => $localized] + $options);
    $id = json($response, 'job.id');

    return is_string($id) ? $id : throw new LogicException('fields.convert failed: ' . $response->getContent());
}

it('stops translating a field, keeping the chosen language in both versions', function (): void {
    $fixture = ContentFixture::create();
    $both = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    operation($fixture->paths, $fixture->session, 'records.update', ['id' => $both, 'version' => versionOf($fixture->paths, $both), 'values' => ['title' => ['en' => 'Hi']]]);
    $catalanOnly = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Només']], publish: false);
    $englishOnly = $fixture->record($fixture->newsModel, ['title' => ['en' => 'Only']], publish: false);
    $jobId = startTranslation($fixture, $fixture->newsModel, $fixture->fields['title'], false, ['fromLocale' => 'en']);
    $checked = runJob($fixture, $jobId);

    expect(json($checked, 'job.state'))->toBe('checked')
        ->and(json($checked, 'job.input.localized'))->toBeFalse()
        ->and(json($checked, 'job.input.fromLocale'))->toBe('en')
        ->and(json($checked, 'job.report.records.kept'))->toBe(['count' => 1, 'samples' => [$englishOnly]])
        ->and(json($checked, 'job.report.records.changed'))->toBe(['count' => 1, 'samples' => [$both]])
        ->and(json($checked, 'job.report.records.cleared'))->toBe(['count' => 1, 'samples' => [$catalanOnly]])
        ->and(storedValues($fixture, $both, $fixture->fields['title'])['draft'])->toBe(['ca' => 'Hola', 'en' => 'Hi']);

    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $jobId]);
    $done = runJob($fixture, $jobId);
    $field = json(operation($fixture->paths, $fixture->session, 'schema.get'), 'models.2.fields.0');
    $site = $fixture->get('/api/content/news/' . $both, $fixture->contentToken());

    expect(json($done, 'job.state'))->toBe('done')
        ->and(json($done, 'job.report.converted'))->toBe(['kept' => 1, 'changed' => 1, 'cleared' => 1])
        ->and(is_array($field) ? $field['localized'] : null)->toBeFalse()
        ->and(storedValues($fixture, $both, $fixture->fields['title']))->toBe(['draft' => 'Hi', 'published' => 'Hello'])
        ->and(storedValues($fixture, $catalanOnly, $fixture->fields['title'])['draft'])->toBeNull()
        ->and(storedValues($fixture, $englishOnly, $fixture->fields['title'])['draft'])->toBe('Only')
        ->and(json($site, 'data.title'))->toBe('Hello');

    // A shared required field needs its one value to publish.
    $publish = operation($fixture->paths, $fixture->session, 'records.publish', ['id' => $catalanOnly]);

    expect(json($publish, 'errors'))->toBe(['title' => 'required']);
});

it('stops translating a field from the primary language by default', function (): void {
    $fixture = ContentFixture::create();
    $record = $fixture->record($fixture->pageModel, ['heading' => ['ca' => 'Benvinguts', 'en' => 'Welcome']]);
    $jobId = startTranslation($fixture, $fixture->pageModel, $fixture->fields['heading'], false);

    expect(json(operation($fixture->paths, $fixture->session, 'jobs.get', ['id' => $jobId]), 'job.input.fromLocale'))->toBe('ca');

    runJob($fixture, $jobId);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $jobId]);
    runJob($fixture, $jobId);

    expect(storedValues($fixture, $record, $fixture->fields['heading']))->toBe(['draft' => 'Benvinguts', 'published' => 'Benvinguts']);
});

it('starts translating a field with records, in the primary language or in all', function (): void {
    $fixture = ContentFixture::create();
    $kicker = $fixture->addField($fixture->newsModel, ['apiKey' => 'kicker', 'type' => 'text', 'label' => 'Kicker', 'default' => 'Breaking']);
    $record = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola'], 'price' => 3, 'kicker' => 'Live']);
    $empty = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Buit'], 'kicker' => null], publish: false);
    $primary = startTranslation($fixture, $fixture->newsModel, $fixture->fields['price'], true);
    $checked = runJob($fixture, $primary);

    expect(json($checked, 'job.report.records.kept'))->toBe(['count' => 1, 'samples' => [$record]])
        ->and(json($checked, 'job.report.records.changed.count'))->toBe(0)
        ->and(json($checked, 'job.report.records.cleared.count'))->toBe(0);

    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $primary]);
    runJob($fixture, $primary);
    $all = startTranslation($fixture, $fixture->newsModel, $kicker, true, ['copyToAll' => true]);
    runJob($fixture, $all);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $all]);
    runJob($fixture, $all);
    $created = operation($fixture->paths, $fixture->session, 'records.create', ['modelId' => $fixture->newsModel, 'values' => ['title' => ['ca' => 'Nou']]]);

    expect(storedValues($fixture, $record, $fixture->fields['price']))->toBe(['draft' => ['ca' => 3], 'published' => ['ca' => 3]])
        ->and(storedValues($fixture, $record, $kicker))->toBe(['draft' => ['ca' => 'Live', 'en' => 'Live', 'es' => 'Live'], 'published' => ['ca' => 'Live', 'en' => 'Live', 'es' => 'Live']])
        ->and(storedValues($fixture, $empty, $kicker)['draft'])->toBeNull()
        ->and(json($created, 'record.draft.kicker'))->toBe(['ca' => 'Breaking'])
        ->and(json(operation($fixture->paths, $fixture->session, 'schema.get'), 'models.2.fields.6.default'))->toBe('Breaking');
});

it('compares unique values per language, or shared, after the change', function (): void {
    $fixture = ContentFixture::create();
    $code = $fixture->addField($fixture->categoryModel, ['apiKey' => 'code', 'type' => 'text', 'label' => 'Code', 'validations' => ['unique' => true]]);
    $first = $fixture->record($fixture->categoryModel, ['name' => 'A', 'code' => 'alpha']);
    $job = startTranslation($fixture, $fixture->categoryModel, $code, true);
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);
    runJob($fixture, $job);
    $sameInEnglish = operation($fixture->paths, $fixture->session, 'records.create', ['modelId' => $fixture->categoryModel, 'values' => ['name' => 'B', 'code' => ['en' => 'alpha']]]);
    $sameInCatalan = operation($fixture->paths, $fixture->session, 'records.create', ['modelId' => $fixture->categoryModel, 'values' => ['name' => 'C', 'code' => ['ca' => 'alpha']]]);

    expect($sameInEnglish->getStatusCode())->toBe(200)
        ->and(json($sameInCatalan, 'errors'))->toBe(['code.ca' => 'not_unique']);

    // Back to shared from English, the two records would hold the same code.
    $second = json($sameInEnglish, 'record.id');
    operation($fixture->paths, $fixture->session, 'records.update', ['id' => $first, 'version' => versionOf($fixture->paths, $first), 'values' => ['code' => ['en' => 'beta']]]);
    $container = new Container($fixture->paths);
    $schema = $container->schemaFiles()->load();
    $model = $schema->model($fixture->categoryModel) ?? throw new LogicException('No model.');
    $record = $container->records()->find(is_string($second) ? $second : '') ?? throw new LogicException('No record.');
    $container->records()->saveDraft($record, $model, $schema, [...$record->draft, $code => ['en' => 'beta']], null, 'test');
    $back = startTranslation($fixture, $fixture->categoryModel, $code, false, ['fromLocale' => 'en']);
    $checked = runJob($fixture, $back);
    $confirmed = operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $back]);

    expect(json($checked, 'job.report.uniqueConflicts'))->toBe(['count' => 1, 'samples' => [$record->id, $first]])
        ->and([$confirmed->getStatusCode(), json($confirmed, 'reason')])->toBe([409, 'has_duplicates']);
});

it('refuses to confirm a translation change that content written since outdated', function (): void {
    $fixture = ContentFixture::create();
    $record = $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $job = startTranslation($fixture, $fixture->newsModel, $fixture->fields['title'], false, ['fromLocale' => 'en']);
    runJob($fixture, $job);
    operation($fixture->paths, $fixture->session, 'records.update', ['id' => $record, 'version' => versionOf($fixture->paths, $record), 'values' => ['title' => ['en' => 'Hi']]]);
    $confirmed = operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]);

    expect([$confirmed->getStatusCode(), json($confirmed, 'reason')])->toBe([409, 'stale_check']);
});

it('refuses translation changes it cannot make', function (): void {
    $fixture = ContentFixture::create();
    $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hola']]);
    $convert = static fn(array $input): Response => operation($fixture->paths, $fixture->session, 'fields.convert', array_merge(['modelId' => $fixture->newsModel, 'id' => $fixture->fields['title']], array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY)));

    expect(json($convert(['localized' => true]), 'errors'))->toBe(['localized' => 'not_convertible'])
        ->and(json($convert(['localized' => false, 'fromLocale' => 'fr']), 'errors'))->toBe(['fromLocale' => 'unknown_locale'])
        ->and(json($convert(['localized' => false, 'copyToAll' => true]), 'errors'))->toBe(['copyToAll' => 'unsupported'])
        ->and(json($convert(['localized' => 'no']), 'errors'))->toBe(['localized' => 'invalid'])
        ->and(json($convert(['localized' => false, 'type' => 'slug']), 'errors'))->toBe(['type' => 'unknown'])
        ->and(json(operation($fixture->paths, $fixture->session, 'fields.update', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['title'], 'localized' => false]), 'errors'))->toBe(['localized' => 'immutable'])
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.list'), 'jobs'))->toBe([]);
});

it('outdates translation checks when the languages change, and waits for conversions', function (): void {
    $fixture = ContentFixture::create();
    $fixture->record($fixture->newsModel, ['title' => ['ca' => 'Hola', 'en' => 'Hello']]);
    $locales = [['code' => 'ca', 'name' => 'Català', 'status' => 'public'], ['code' => 'en', 'name' => 'English', 'status' => 'public']];
    $job = startTranslation($fixture, $fixture->newsModel, $fixture->fields['title'], false, ['fromLocale' => 'en']);
    runJob($fixture, $job);

    expect(operation($fixture->paths, $fixture->session, 'locales.update', ['locales' => $locales])->getStatusCode())->toBe(200)
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.get', ['id' => $job]), 'job.stale'))->toBeTrue()
        ->and(json(operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $job]), 'reason'))->toBe('stale_check');

    operation($fixture->paths, $fixture->session, 'jobs.cancel', ['id' => $job]);
    $converting = startConversion($fixture, $fixture->categoryModel, $fixture->fields['name'], 'slug');
    runJob($fixture, $converting);
    operation($fixture->paths, $fixture->session, 'jobs.confirm', ['id' => $converting]);
    $refused = operation($fixture->paths, $fixture->session, 'locales.update', ['locales' => $locales]);

    expect([$refused->getStatusCode(), json($refused, 'reason')])->toBe([409, 'converting']);

    runJob($fixture, $converting);

    expect(operation($fixture->paths, $fixture->session, 'locales.update', ['locales' => $locales])->getStatusCode())->toBe(200);
});
