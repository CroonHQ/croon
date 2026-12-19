<?php

declare(strict_types=1);

use Croon\Application;
use Croon\Container;
use Croon\Extension\Catalogs;
use Croon\Extension\Core;
use Croon\Extension\LoadedPackage;
use Croon\Extension\MailFailed as ExtensionMailFailed;
use Croon\Extension\PublicAnswer;
use Croon\Extension\PublicEndpoint;
use Croon\Extension\PublicRequest;
use Croon\Extension\PublicServices;
use Croon\Extension\Registry;
use Croon\Paths;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\FakeMailer;
use Croon\Tests\Support\FormsPackage;
use Croon\Tests\Support\LargeBodyPackage;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The fixture's content with the forms package loaded and a `contact`
 * form: a required `name` and `email`, a plain `message`, a `newsletter`
 * switch, and `cv`, which holds the ID of the file sent as `cv`.
 *
 * @return array{0: ContentFixture, 1: string}
 */
function formsContent(): array
{
    FormsPackage::$changes = [];
    testPackages([new FormsPackage()]);
    $content = ContentFixture::create();
    $form = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'contact', 'kind' => 'form', 'label' => 'Contact']), 'model.id');

    foreach ([
        ['apiKey' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true],
        ['apiKey' => 'email', 'type' => 'email', 'label' => 'Email', 'required' => true],
        ['apiKey' => 'message', 'type' => 'longText', 'label' => 'Message'],
        ['apiKey' => 'newsletter', 'type' => 'boolean', 'label' => 'Newsletter'],
        ['apiKey' => 'cv', 'type' => 'text', 'label' => 'CV'],
    ] as $field) {
        $content->addField($form, $field);
    }

    return [$content, $form];
}

/**
 * A request to the forms package's public endpoint, as a site sends it.
 *
 * @param  array<string, string>  $server
 * @param  array<string, mixed>  $fields
 * @param  array<string, UploadedFile>  $files
 */
function formsRequest(Paths $paths, string $method, string $path, ?string $json = null, array $server = [], array $fields = [], array $files = []): Response
{
    $request = Request::create('/api/' . FormsPackage::ENDPOINT . $path, $method, $fields, server: $server, files: $files, content: $json);

    if ($json !== null) {
        $request->headers->set('Content-Type', 'application/json');
    }

    return (new Application(testContainer($paths)))->handle($request);
}

/**
 * Runs an operation as the fixture's admin; keys that are not names are
 * dropped.
 *
 * @param  array<mixed>  $input
 */
function formsCall(ContentFixture $content, string $name, array $input = []): Response
{
    return operation($content->paths, $content->session, $name, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
}

/**
 * The list at a dot path of a JSON response body, each item an array.
 *
 * @return list<array<mixed>>
 */
function formsList(Response $response, string $path): array
{
    $list = json($response, $path);

    return is_array($list) ? array_values(array_filter($list, is_array(...))) : [];
}

/**
 * Submits `$values` to the contact form as JSON.
 *
 * @param  array<string, mixed>  $values
 */
function formsSubmit(Paths $paths, array $values): Response
{
    return formsRequest($paths, 'POST', '/contact', json_encode($values, JSON_THROW_ON_ERROR));
}

/**
 * The ID of a valid submission to the contact form.
 */
function formsSubmission(Paths $paths, string $name = 'Ada'): string
{
    return jsonText(formsSubmit($paths, ['name' => $name, 'email' => 'ada@example.com']), 'id');
}

/**
 * Sends email through the server's mail function, with links to `$panelUrl`.
 */
function formsMailSettings(ContentFixture $content, string $panelUrl): void
{
    $saved = operation($content->paths, $content->session, 'mail.update', [
        'transport' => 'php',
        'fromAddress' => '',
        'fromName' => '',
        'panelUrl' => $panelUrl,
        'smtpHost' => '',
        'smtpPort' => 587,
        'smtpEncryption' => 'auto',
        'smtpUsername' => '',
    ]);

    if ($saved->getStatusCode() !== 200) {
        throw new LogicException('mail.update failed: ' . $saved->getContent());
    }
}

it('refuses to create forms without a package that enables them, and keeps those in the files', function (): void {
    $content = ContentFixture::create();
    $refused = operation($content->paths, $content->session, 'models.create', ['apiKey' => 'contact', 'kind' => 'form', 'label' => 'Contact']);
    $schema = operation($content->paths, $content->session, 'schema.get');

    expect(json($refused, 'errors'))->toBe(['kind' => 'pro_required'])
        ->and(json($schema, 'modelKinds'))->toBe(['collection', 'singleton', 'block'])
        ->and(json($schema, 'formTypes'))->toBe(['text', 'longText', 'number', 'boolean', 'dateTime', 'select', 'multiSelect', 'url', 'email']);

    [$content, $form] = formsContent();
    $id = formsSubmission($content->paths);
    testPackages([]);
    $kept = operation($content->paths, $content->session, 'schema.get');

    expect(json($kept, 'modelKinds'))->toBe(['collection', 'singleton', 'block'])
        ->and(array_column(formsList($kept, 'models'), 'kind', 'id')[$form] ?? null)->toBe('form')
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'valid'))->toBeTrue()
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeTrue()
        ->and(json(operation($content->paths, $content->session, 'records.get', ['id' => $id]), 'record.draft.name'))->toBe('Ada')
        ->and(formsSubmit($content->paths, ['name' => 'Ada'])->getStatusCode())->toBe(404);
});

it('offers the form kind with a package, and lists forms between models and blocks', function (): void {
    [$content, $form] = formsContent();
    $block = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'hero', 'kind' => 'block', 'label' => 'Hero']), 'model.id');
    $schema = operation($content->paths, $content->session, 'schema.get');
    $ids = array_column(formsList($schema, 'models'), 'id');
    $file = json_decode((string) file_get_contents($content->paths->schema('models/contact.json')), true);

    expect(json($schema, 'modelKinds'))->toBe(['collection', 'singleton', 'block', 'form'])
        ->and(array_slice($ids, -2))->toBe([$form, $block])
        ->and($file)->not->toHaveKey('personalData')
        ->and(json(operation($content->paths, $content->session, 'models.reorder', ['ids' => [$form]]), 'errors'))->toBe(['ids' => 'unknown_model'])
        ->and(json(operation($content->paths, $content->session, 'navigation.get'), 'items'))->not->toContain(['kind' => 'model', 'modelId' => $form]);
});

it('keeps forms to shared fields of the types that fit them, without the options of content', function (): void {
    [$content, $form] = formsContent();
    $field = static fn(array $input): mixed => json(formsCall($content, 'fields.create', ['modelId' => $form, 'label' => 'Extra', 'apiKey' => 'extra', ...$input]), 'errors');
    $update = static fn(array $input): mixed => json(formsCall($content, 'models.update', ['id' => $form, ...$input]), 'errors');

    expect($field(['type' => 'text', 'localized' => true]))->toBe(['localized' => 'form_shared'])
        ->and($field(['type' => 'media']))->toBe(['type' => 'unsupported'])
        ->and($field(['type' => 'longText', 'settings' => ['format' => 'markdown']]))->toBe(['settings' => 'unsupported'])
        ->and($field(['type' => 'select', 'settings' => ['options' => [['value' => 'a', 'label' => 'A']]]]))->toBeNull()
        ->and($update(['publicRead' => true]))->toBe(['publicRead' => 'invalid'])
        ->and($update(['publishOnSave' => true]))->toBe(['publishOnSave' => 'invalid'])
        ->and($update(['personalData' => true]))->toBe(['personalData' => 'invalid'])
        ->and($update(['allLocalesRequired' => true]))->toBe(['allLocalesRequired' => 'invalid'])
        ->and($update(['defaultOrder' => ['by' => 'updatedAt', 'direction' => 'desc']]))->toBe(['defaultOrder' => 'invalid'])
        ->and(json(operation($content->paths, $content->session, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => 'contact', 'type' => 'relation', 'label' => 'Contact', 'settings' => ['models' => [$form]]]), 'errors'))->toBe(['settings' => 'invalid_reference']);
});

it('lists a form by any of its fields, long text included, for the form and for each person', function (): void {
    [$content, $form] = formsContent();
    $fields = testContainer($content->paths)->liveSchema()->load()->model($form)->fields ?? [];
    $message = $fields[2]->id ?? '';
    $email = $fields[1]->id ?? '';
    $chosen = ['fields' => [$message, $email]];
    $updated = formsCall($content, 'models.update', ['id' => $form, 'listColumns' => $chosen]);
    $preferences = operation($content->paths, $content->session, 'account.preferences.update', ['listColumns' => [$form => $chosen]]);

    expect(json($updated, 'model.listColumns.fields'))->toBe([$message, $email])
        ->and(json($preferences, "preferences.listColumns.{$form}.fields"))->toBe([$message, $email])
        // Content models keep to short values.
        ->and(json(operation($content->paths, $content->session, 'models.update', ['id' => $content->newsModel, 'listColumns' => ['fields' => [$content->fields['body']]]]), 'errors'))
        ->toBe(['listColumns.fields.0' => 'invalid']);
});

it('takes submissions through the public endpoint, checked as records.create checks values', function (): void {
    [$content, $form] = formsContent();
    $created = formsSubmit($content->paths, ['name' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hola', 'newsletter' => true]);
    $id = jsonText($created, 'id');
    $record = operation($content->paths, $content->session, 'records.get', ['id' => $id]);

    expect($created->getStatusCode())->toBe(200)
        ->and($created->headers->get('Cache-Control'))->toContain('no-store')
        ->and($created->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and(json($record, 'record.draft'))->toBe(['name' => 'Ada', 'email' => 'ada@example.com', 'message' => 'Hola', 'newsletter' => true])
        ->and(json($record, 'record.status'))->toBe('draft')
        ->and(json($record, 'editors.createdBy'))->toBeNull()
        ->and(json(operation($content->paths, $content->session, 'records.list', ['modelId' => $form]), 'total'))->toBe(1)
        ->and(FormsPackage::$changes)->toBe(['created ' . $id])
        ->and(json(formsSubmit($content->paths, ['email' => 'nope', 'colour' => 'red']), 'errors'))->toBe(['colour' => 'unknown', 'email' => 'invalid'])
        ->and(json(formsSubmit($content->paths, ['email' => 'ada@example.com']), 'errors'))->toBe(['name' => 'required'])
        ->and(json(formsRequest($content->paths, 'GET', '/contact'), 'fields.1'))->toBe(['apiKey' => 'email', 'type' => 'email', 'required' => true]);
});

it('throttles what one address sends with the window it names', function (): void {
    [$content] = formsContent();

    foreach (range(1, 3) as $attempt) {
        formsSubmit($content->paths, ['name' => 'Ada']);
    }

    $held = formsSubmit($content->paths, ['name' => 'Ada', 'email' => 'ada@example.com']);

    expect($held->getStatusCode())->toBe(429)
        ->and(json($held, 'retryAfter'))->toBeGreaterThan(3500);
});

it('only reads and deletes submissions in the admin API', function (): void {
    [$content, $form] = formsContent();
    $id = formsSubmission($content->paths);
    $denied = static fn(string $name, array $input): mixed => json(formsCall($content, $name, $input), 'reason');

    expect($denied('records.update', ['id' => $id, 'version' => versionOf($content->paths, $id), 'values' => ['name' => 'Eve']]))->toBe('form_records')
        ->and($denied('records.publish', ['id' => $id]))->toBe('form_records')
        ->and($denied('records.schedule', ['id' => $id, 'publishAt' => '2099-01-01T10:00:00Z']))->toBe('form_records')
        ->and($denied('records.addLocale', ['id' => $id, 'version' => versionOf($content->paths, $id), 'locale' => 'es']))->toBe('form_records')
        ->and($denied('records.duplicate', ['id' => $id]))->toBe('form_records')
        ->and($denied('records.move', ['id' => $id, 'after' => null]))->toBe('form_records')
        ->and($denied('records.unpublish', ['id' => $id]))->toBe('form_records')
        ->and($denied('records.removeLocale', ['id' => $id, 'version' => versionOf($content->paths, $id), 'locale' => 'en']))->toBe('form_records')
        ->and($denied('records.unschedule', ['id' => $id, 'action' => 'publish']))->toBe('form_records')
        ->and($denied('records.restoreRevision', ['id' => jsonText(formsCall($content, 'records.revisions', ['id' => $id]), 'revisions.0.id'), 'version' => versionOf($content->paths, $id)]))->toBe('form_records')
        ->and($denied('records.create', ['modelId' => $form, 'values' => ['name' => 'Eve']]))->toBe('form_records')
        ->and($denied('seeders.mark', ['recordId' => $id]))->toBe('form_records')
        ->and(json(operation($content->paths, $content->session, 'records.publishMany', ['ids' => [$id]]), 'results'))->toBe([['id' => $id, 'status' => 'form_records']])
        ->and(json(operation($content->paths, $content->session, 'samples.keep', ['ids' => [$id]]), 'results'))->toBe([['id' => $id, 'status' => 'form_records']])
        ->and(operation($content->paths, $content->session, 'previews.link', ['id' => $id])->getStatusCode())->toBe(404)
        ->and(operation($content->paths, $content->session, 'records.delete', ['id' => $id])->getStatusCode())->toBe(200)
        ->and(FormsPackage::$changes)->toBe(['created ' . $id, 'deleted ' . $id]);
});

it('never serves submissions to sites or lists them with content', function (): void {
    [$content, $form] = formsContent();
    formsSubmission($content->paths);
    $token = $content->contentToken(preview: true);
    $call = static fn(string $name, array $input = []): Response => formsCall($content, $name, $input);
    $sync = $content->get('/api/sync?payload=full', $token);

    expect($content->get('/api/content/contact', $token)->getStatusCode())->toBe(404)
        ->and($content->get('/api/content/contact?preview=true', $token)->getStatusCode())->toBe(404)
        ->and($call('contentApi.query', ['model' => 'contact'])->getStatusCode())->toBe(404)
        ->and(array_column(formsList($sync, 'data'), 'model'))->not->toContain('contact')
        ->and(jsonText($call('schema.types'), 'typescript'))->not->toContain('Contact')
        ->and(json($call('records.pending'), 'total'))->toBe(0)
        ->and(json($call('records.scheduled'), 'total'))->toBe(0)
        ->and(array_column(formsList($call('dashboard.get'), 'models'), 'modelId'))->not->toContain($form)
        ->and(json($call('dashboard.get'), 'recent'))->toBe([])
        ->and(json($call('samples.generate', ['modelId' => $form, 'count' => 1]), 'reason'))->toBe('form_records');
});

it('calls the webhooks that ask for new records, the only event a form may be named for', function (): void {
    testPackages([new FormsPackage()]);
    $hooks = Croon\Tests\Support\WebhookHarness::create();
    $form = jsonText($hooks->operation('models.create', ['apiKey' => 'contact', 'kind' => 'form', 'label' => 'Contact']), 'model.id');
    $hooks->operation('fields.create', ['modelId' => $form, 'apiKey' => 'name', 'type' => 'text', 'label' => 'Name']);
    $refused = $hooks->operation('webhooks.create', ['name' => 'Leads', 'url' => 'https://hooks.example.com/leads', 'events' => ['record.published'], 'models' => [$form]]);
    $hooks->webhook(['name' => 'Leads', 'url' => 'https://hooks.example.com/leads', 'events' => ['record.created'], 'models' => [$form], 'debounceSeconds' => 0]);
    $id = jsonText(formsRequest($hooks->content->paths, 'POST', '/contact', json_encode(['name' => 'Ada'], JSON_THROW_ON_ERROR)), 'id');
    // The submission queued its delivery on the real clock, which may be past the harness's frozen one.
    $hooks->clock->advance('PT1M');
    $hooks->deliver();

    expect(json($refused, 'errors'))->toBe(['models.0' => 'invalid_reference'])
        ->and($hooks->sentEvents()[0] ?? null)->toMatchArray(['event' => 'record.created', 'record' => ['id' => $id, 'model' => 'contact']]);
});

it('answers preflights and errors with CORS, and never says what failed', function (): void {
    [$content] = formsContent();
    $preflight = formsRequest($content->paths, 'OPTIONS', '/contact');
    $boom = formsRequest($content->paths, 'POST', '/boom', '{}');
    $unknown = request('GET', '/api/no-such-thing', $content->paths->root);

    expect($preflight->getStatusCode())->toBe(204)
        ->and($preflight->headers->get('Access-Control-Allow-Methods'))->toBe('GET, HEAD, POST, OPTIONS')
        ->and($preflight->headers->get('Access-Control-Allow-Headers'))->toBe('Content-Type, Authorization')
        ->and($boom->getStatusCode())->toBe(500)
        ->and((string) $boom->getContent())->not->toContain('hunter2')
        ->and($boom->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($unknown->getStatusCode())->toBe(404)
        ->and($unknown->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and(request('GET', '/api/mcp', $content->paths->root)->getStatusCode())->toBe(405)
        ->and(request('GET', '/api/admin/schema.get', $content->paths->root)->getStatusCode())->toBe(405);
});

it('caps and reads the body, and deletes uploaded files once it answered', function (): void {
    [$content] = formsContent();
    $tooLarge = formsRequest($content->paths, 'POST', '/echo', '{}', ['CONTENT_LENGTH' => '2000000']);
    $invalid = formsRequest($content->paths, 'POST', '/echo', '{"name":');
    $plain = formsRequest($content->paths, 'POST', '/echo', server: ['CONTENT_TYPE' => 'text/plain'] + ['HTTP_X_TEST' => 'yes'], fields: []);
    $json = formsRequest($content->paths, 'POST', '/echo?page=2', '{"name":"Ada"}', ['HTTP_X_TEST' => 'yes']);
    $upload = tempnam(sys_get_temp_dir(), 'croon-upload');
    file_put_contents((string) $upload, 'PDF');
    $multipart = formsRequest($content->paths, 'POST', '/echo', server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'], fields: ['name' => 'Ada'], files: [
        'cv' => new UploadedFile((string) $upload, '../../cv.pdf', 'application/pdf', null, true),
    ]);

    expect($tooLarge->getStatusCode())->toBe(413)
        ->and($invalid->getStatusCode())->toBe(400)
        ->and($plain->getStatusCode())->toBe(200)
        ->and(json($json, 'json'))->toBe(['name' => 'Ada'])
        ->and(json($json, 'query'))->toBe(['page' => '2'])
        ->and(json($json, 'header'))->toBe('yes')
        ->and(json($json, 'clientIp'))->toBe('127.0.0.1')
        ->and($json->headers->get('Cache-Control'))->toContain('max-age=5')
        ->and(json($multipart, 'fields'))->toBe(['name' => 'Ada'])
        ->and(json($multipart, 'files'))->toBe([['field' => 'cv', 'name' => 'cv.pdf', 'type' => 'application/pdf', 'size' => 3, 'readable' => true]])
        ->and(is_file((string) $upload))->toBeFalse();
});

it('refuses a body of another type', function (): void {
    [$content] = formsContent();
    $request = Request::create('/api/' . FormsPackage::ENDPOINT . '/echo', 'POST', content: 'name=Ada');
    $request->headers->set('Content-Type', 'text/plain');

    expect((new Application(testContainer($content->paths)))->handle($request)->getStatusCode())->toBe(415);
});

it('refuses public endpoints named as the core names its own, or twice', function (): void {
    $endpoint = new class implements PublicEndpoint {
        public function handle(PublicRequest $request, PublicServices $services): PublicAnswer
        {
            return PublicAnswer::json([]);
        }
    };
    $package = static fn(string ...$names): LoadedPackage => new LoadedPackage('acme', new class ($endpoint, array_values($names)) implements Croon\Extension\Extension {
        /**
         * @param  list<string>  $names
         */
        public function __construct(private PublicEndpoint $endpoint, private array $names) {}

        public function register(Registry $registry): void
        {
            foreach ($this->names as $name) {
                $registry->addPublicEndpoint($name, $this->endpoint);
            }
        }
    });

    expect(fn() => Catalogs::of(new Core(), $package('content')))->toThrow(LogicException::class)
        ->and(fn() => Catalogs::of(new Core(), $package('Forms')))->toThrow(LogicException::class)
        ->and(fn() => Catalogs::of(new Core(), $package('forms', 'forms')))->toThrow(LogicException::class)
        ->and(array_keys(Catalogs::of(new Core(), $package('order-forms'))->publicEndpoints()))->toBe(['order-forms']);
});

it('gives operations of packages their settings, secrets, signer, schema, and the panel address', function (): void {
    [$content, $form] = formsContent();
    $remember = static fn(): Response => operation($content->paths, $content->session, 'testForms.remember', ['note' => 'hola']);
    $before = $remember();
    formsMailSettings($content, 'https://cms.example.com/site/');
    $settings = testContainer($content->paths)->connection()->fetchAll("SELECT name, value FROM croon_settings WHERE name LIKE 'ext/%' ORDER BY name");

    expect(json($before, 'note'))->toBe(['text' => 'hola'])
        ->and(json($before, 'secret'))->toBe('hola')
        ->and(json($before, 'verified'))->toBeTrue()
        ->and(json($before, 'forms'))->toBe([$form])
        ->and(json($before, 'panelUrl'))->toBeNull()
        ->and(json($before, 'installationUrl'))->toBeNull()
        ->and(json($after = $remember(), 'panelUrl'))->toBe('https://cms.example.com/site/admin/forms')
        ->and(json($after, 'installationUrl'))->toBe('https://cms.example.com/site/media/a/r1/photo.jpg')
        ->and(array_column($settings, 'name'))->toBe(['ext/test/note', 'ext/test/secret/key'])
        ->and($settings[1]['value'] ?? '')->not->toContain('hola');
});

it('gives public endpoints email through the installation, to several addresses with a Reply-To, in plain text or with HTML', function (): void {
    [$content] = formsContent();
    $mailer = new FakeMailer();
    $services = (new Container($content->paths, mailer: $mailer, packages: testContainerPackages()))->extensionServices();
    $ready = $services->mail()->ready();
    formsMailSettings($content, 'https://cms.example.com');
    $services->mail()->send(['sales@example.com', 'team@example.com'], 'New message', 'Hola', 'ada@example.com');
    $services->mail()->sendHtml(['sales@example.com'], 'New message', 'Hola', '<p>Hola</p>', 'ada@example.com');
    $mailer->failure = 'Refused';

    expect($ready)->toBeFalse()
        ->and($services->mail()->ready())->toBeTrue()
        ->and($mailer->sent[0]->to ?? null)->toBe('sales@example.com')
        ->and($mailer->sent[0]->alsoTo ?? null)->toBe(['team@example.com'])
        ->and($mailer->sent[0]->replyTo ?? null)->toBe('ada@example.com')
        ->and($mailer->sent[0]->fromAddress ?? null)->toBe('noreply@cms.example.com')
        ->and($mailer->sent[0] ?? null)->toHaveProperty('html', null)
        ->and($mailer->sent[1]->html ?? null)->toBe('<p>Hola</p>')
        ->and($mailer->sent[1]->replyTo ?? null)->toBe('ada@example.com')
        ->and(fn() => $services->mail()->sendHtml(['sales@example.com'], 'New message', 'Hola', '<p>Hola</p>'))->toThrow(ExtensionMailFailed::class, 'Refused')
        ->and(fn() => $services->mail()->send(['sales@example.com'], 'New message', 'Hola'))->toThrow(ExtensionMailFailed::class, 'Refused')
        ->and(fn() => $services->mail()->send([], 'New message', 'Hola'))->toThrow(ExtensionMailFailed::class);
});

it('keeps a private file deleted in a change that rolls back', function (): void {
    [$content] = formsContent();
    $container = testContainer($content->paths);
    $files = $container->extensionServices()->files('test');
    $source = tempnam(sys_get_temp_dir(), 'croon-private');
    file_put_contents((string) $source, 'Hola');
    $id = $files->store((string) $source, 'cv.pdf', 'application/pdf');

    try {
        $container->connection()->transaction(static function () use ($files, $id): void {
            $files->delete($id);

            throw new RuntimeException('Rolled back.');
        });
    } catch (RuntimeException) {
    }

    expect($files->open($id))->not->toBeNull();
});

it('opens a private file by its ID only, and deletes it', function (): void {
    [$content] = formsContent();
    $files = testContainer($content->paths)->extensionServices()->files('test');
    $source = tempnam(sys_get_temp_dir(), 'croon-private');
    file_put_contents((string) $source, 'Hola');
    $id = $files->store((string) $source, 'cv.pdf', 'application/pdf');
    $file = $files->open($id);
    $path = $file === null ? '' : $file->path;

    expect([$file?->name, $file?->type, $file?->size])->toBe(['cv.pdf', 'application/pdf', 4])
        ->and(str_starts_with($path, $content->paths->storage('private/test/')))->toBeTrue()
        ->and(is_file($content->paths->storage('private/.htaccess')))->toBeTrue()
        ->and(request('GET', '/storage/private/test/' . $id, $content->paths->root)->getStatusCode())->toBe(404)
        ->and($files->open('../../config.php'))->toBeNull();

    $files->delete($id);

    expect($files->open($id))->toBeNull()
        ->and(is_file($path))->toBeFalse();
});

/**
 * Submits to the contact form with a file as `cv`, and returns the
 * submission's ID and the ID of the file kept with it.
 *
 * @return array{0: string, 1: string}
 */
function formsSubmissionWithFile(Paths $paths): array
{
    $upload = tempnam(sys_get_temp_dir(), 'croon-upload');
    file_put_contents((string) $upload, 'PDF');
    $sent = formsRequest($paths, 'POST', '/contact', server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'], fields: ['name' => 'Ada', 'email' => 'ada@example.com'], files: [
        'cv' => new UploadedFile((string) $upload, 'cv.pdf', 'application/pdf', null, true),
    ]);
    $id = jsonText($sent, 'id');

    return [$id, jsonText(formsCallAs($paths, 'records.get', ['id' => $id]), 'record.draft.cv')];
}

/**
 * Runs an operation as the admin of the forms fixture at `$paths`.
 *
 * @param  array<string, mixed>  $input
 */
function formsCallAs(Paths $paths, string $name, array $input): Response
{
    return operation($paths, signIn($paths), $name, $input);
}

it('never deletes a file the request names that PHP did not receive', function (): void {
    [$content] = formsContent();
    $victim = (string) tempnam(sys_get_temp_dir(), 'croon-victim');
    file_put_contents($victim, 'kept');

    formsRequest($content->paths, 'POST', '/contact', server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'], fields: ['name' => 'Ada', 'email' => 'ada@example.com'], files: [
        'cv' => new UploadedFile($victim, 'cv.pdf', 'application/pdf', UPLOAD_ERR_OK, false),
    ]);

    expect(is_file($victim))->toBeTrue();

    unlink($victim);
});

it('tells record watchers of a deleted submission, whose files go once the deletion commits', function (): void {
    [$content] = formsContent();
    [$id, $file] = formsSubmissionWithFile($content->paths);
    $files = testContainer($content->paths)->extensionServices()->files('test');
    $kept = $files->open($file) !== null;
    $deleted = operation($content->paths, $content->session, 'records.delete', ['id' => $id]);

    expect($kept)->toBeTrue()
        ->and($deleted->getStatusCode())->toBe(200)
        ->and(FormsPackage::$changes)->toBe(['created ' . $id, 'deleted ' . $id])
        ->and($files->open($file))->toBeNull();
});

it('tells record watchers of each record when a form is deleted with its records', function (): void {
    [$content, $form] = formsContent();
    [$first, $firstFile] = formsSubmissionWithFile($content->paths);
    [$second, $secondFile] = formsSubmissionWithFile($content->paths);
    $job = jsonText(operation($content->paths, $content->session, 'models.delete', ['id' => $form, 'deleteRecords' => true, 'confirm' => 'contact']), 'job.id');

    for ($run = 0; $run < 20 && in_array(json(operation($content->paths, $content->session, 'jobs.get', ['id' => $job]), 'job.state'), ['checking', 'converting'], true); $run++) {
        operation($content->paths, $content->session, 'jobs.run', ['id' => $job]);
    }

    $files = testContainer($content->paths)->extensionServices()->files('test');

    expect(json(operation($content->paths, $content->session, 'jobs.get', ['id' => $job]), 'job.state'))->toBe('done')
        ->and(FormsPackage::$changes)->toContain('deleted ' . $first, 'deleted ' . $second)
        ->and($files->open($firstFile))->toBeNull()
        ->and($files->open($secondFile))->toBeNull();
});

it('tells record watchers what a record replaced whole by an import named before', function (): void {
    [$content, $form] = formsContent();
    [$id, $file] = formsSubmissionWithFile($content->paths);
    $container = testContainer($content->paths);
    $records = $container->records();
    $record = $records->find($id) ?? throw new LogicException('No submission.');
    $schema = $container->liveSchema()->load();
    $cv = $schema->model($form)?->fields[4]->id ?? '';
    $replacement = new Croon\Content\Record($record->id, $record->modelId, array_diff_key($record->draft, [$cv => true]), null, $record->createdAt, $record->updatedAt, null, createdBy: $record->createdBy, updatedBy: $record->updatedBy);
    $container->connection()->transaction(static fn(): bool => $records->import($replacement, $schema->model($form) ?? throw new LogicException('No form.'), $schema, 'system'));

    expect(FormsPackage::$changes)->toBe(['created ' . $id, 'rewritten ' . $id])
        ->and($container->extensionServices()->files('test')->open($file))->toBeNull();
});

/**
 * Keeps a file of `$type` named `$name` as the test package does, and
 * downloads it through the package's endpoint.
 */
function formsDownload(Paths $paths, string $name, string $type): Response
{
    $source = tempnam(sys_get_temp_dir(), 'croon-private');
    file_put_contents((string) $source, 'Hola');
    $id = testContainer($paths)->extensionServices()->files('test')->store((string) $source, $name, $type);

    return formsRequest($paths, 'GET', '/file/' . $id);
}

it('streams a private file as a sandboxed attachment that is never sniffed, cached, or read across sites', function (): void {
    [$content] = formsContent();
    $pdf = formsDownload($content->paths, 'cv.pdf', 'application/pdf');
    ob_start();
    $pdf->sendContent();
    $body = ob_get_clean();

    expect($pdf->getStatusCode())->toBe(200)
        ->and($pdf)->toBeInstanceOf(Symfony\Component\HttpFoundation\BinaryFileResponse::class)
        ->and($body)->toBe('Hola')
        ->and($pdf->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($pdf->headers->get('Content-Disposition'))->toBe('attachment; filename=cv.pdf')
        ->and($pdf->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($pdf->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($pdf->headers->get('Content-Security-Policy'))->toBe('sandbox')
        ->and($pdf->headers->get('Access-Control-Allow-Origin'))->toBeNull()
        ->and(formsDownload($content->paths, 'page.html', 'text/html')->headers->get('Content-Type'))->toBe('application/octet-stream')
        ->and(formsDownload($content->paths, 'logo.svg', 'image/svg+xml; charset=utf-8')->headers->get('Content-Type'))->toBe('application/octet-stream')
        ->and(formsDownload($content->paths, 'notes.txt', 'TEXT/PLAIN; charset=utf-8')->headers->get('Content-Type'))->toBe('text/plain; charset=utf-8');
});

it('names a downloaded file safely, whatever its name holds', function (): void {
    [$content] = formsContent();
    $disposition = static fn(string $name): ?string => formsDownload($content->paths, $name, 'application/pdf')->headers->get('Content-Disposition');

    expect($disposition('my "cv".pdf'))->toBe('attachment; filename="my _cv_.pdf"; filename*=utf-8\'\'my%20%22cv%22.pdf')
        ->and($disposition("cv\r\nSet-Cookie: a=b.pdf"))->toBe('attachment; filename="cvSet-Cookie_ a_b.pdf"; filename*=utf-8\'\'cvSet-Cookie%3A%20a%3Db.pdf')
        ->and($disposition('currículum àç.pdf'))->toBe('attachment; filename="curr_culum _.pdf"; filename*=utf-8\'\'curr%C3%ADculum%20%C3%A0%C3%A7.pdf')
        ->and($disposition('../../etc/passwd'))->toBe('attachment; filename=....etcpasswd')
        ->and($disposition("\0"))->toBe('attachment; filename=file');
});

it('answers 404 with CORS for a private file no longer on disk', function (): void {
    [$content] = formsContent();
    $ghost = formsRequest($content->paths, 'GET', '/ghost');

    expect($ghost->getStatusCode())->toBe(404)
        ->and($ghost->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and($ghost->headers->get('Content-Disposition'))->toBeNull();
});

it('gives packages the installation\'s database for their own tables', function (): void {
    [$content] = formsContent();
    $connection = testContainer($content->paths)->extensionServices()->connection();
    $connection->execute('CREATE TABLE ' . $connection->table('test_reads') . ' (record_id CHAR(36) NOT NULL)');
    $connection->execute('INSERT INTO ' . $connection->table('test_reads') . " (record_id) VALUES ('a')");

    expect(testContainer($content->paths)->extensionServices()->connection()->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('test_reads')))->toBe(1);
});

it('keeps types made for forms alone to forms, on every change and when reading the files', function (): void {
    [$content, $form] = formsContent();
    $block = jsonText(formsCall($content, 'models.create', ['apiKey' => 'hero', 'kind' => 'block', 'label' => 'Hero']), 'model.id');
    $field = static fn(string $modelId): Response => formsCall($content, 'fields.create', ['modelId' => $modelId, 'apiKey' => 'upload', 'type' => 'test.file', 'label' => 'Upload']);
    $schema = formsCall($content, 'schema.get');
    $accepted = $field($form);
    $inNews = $field($content->newsModel);
    $inBlock = $field($block);
    $news = (array) json_decode((string) file_get_contents($content->paths->schema('models/news.json')), true);
    $news['fields'] = [...(is_array($news['fields'] ?? null) ? $news['fields'] : []), ['id' => 'f_upload000000', 'apiKey' => 'upload', 'type' => 'test.file', 'label' => 'Upload', 'presentation' => ['editor' => 'input']]];
    file_put_contents($content->paths->schema('models/news.json'), json_encode($news, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

    expect(json($schema, 'formOnlyTypes'))->toBe(['test.file'])
        ->and(json($schema, 'formTypes'))->toContain('test.file')
        ->and($accepted->getStatusCode())->toBe(200)
        ->and(json($inNews, 'errors'))->toBe(['type' => 'unsupported'])
        ->and(json($inBlock, 'errors'))->toBe(['type' => 'unsupported'])
        ->and(json(formsCall($content, 'schema.status'), 'errors'))->toBe(['models/news.json: fields.6.type' => 'unsupported']);
});

it('refuses unique fields in forms, which would tell what others sent', function (): void {
    [$content, $form] = formsContent();

    expect(json(formsCall($content, 'fields.create', ['modelId' => $form, 'apiKey' => 'code', 'type' => 'text', 'label' => 'Code', 'validations' => ['unique' => true]]), 'errors'))
        ->toBe(['validations.unique' => 'unsupported']);
});

it('takes a form only once a yes or no that must be yes is yes, and keeps that rule to forms', function (): void {
    [$content, $form] = formsContent();
    $terms = formsCall($content, 'fields.create', ['modelId' => $form, 'apiKey' => 'terms', 'type' => 'boolean', 'label' => 'Terms', 'validations' => ['accepted' => ['description' => ' Accept the terms. ']]]);
    $sender = ['name' => 'Ada', 'email' => 'ada@example.com'];

    expect(json($terms, 'field.validations'))->toBe(['accepted' => ['description' => 'Accept the terms.']])
        ->and(json(formsSubmit($content->paths, $sender), 'errors'))->toBe(['terms' => 'accepted'])
        // Leaving it out on purpose does not get past it either.
        ->and(json(formsSubmit($content->paths, ['terms' => null] + $sender), 'errors'))->toBe(['terms' => 'accepted'])
        ->and(formsSubmit($content->paths, ['terms' => true] + $sender)->getStatusCode())->toBe(200)
        ->and(json(formsCall($content, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => 'terms', 'type' => 'boolean', 'label' => 'Terms', 'validations' => ['accepted' => []]]), 'errors'))
        ->toBe(['validations.accepted' => 'unsupported']);
});

it('caps the fields of a form body apart from its files', function (): void {
    [$content] = formsContent();
    $large = formsRequest($content->paths, 'POST', '/echo', server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'], fields: ['message' => str_repeat('a', 1_100_000)]);

    expect($large->getStatusCode())->toBe(413)
        ->and($large->headers->get('Access-Control-Allow-Origin'))->toBe('*');
});

it('answers 413 for a body or file PHP refused, unless the endpoint answers it itself', function (): void {
    $send = static function (Paths $paths, string $path, int $error, array $server = []): Response {
        // The core deletes what was uploaded, so each request has a file of its own.
        $file = new UploadedFile((string) tempnam(sys_get_temp_dir(), 'croon-upload'), 'photo.jpg', 'image/jpeg', $error, true);

        return (new Application(testContainer($paths)))->handle(Request::create(
            '/api/' . $path,
            'POST',
            ['name' => 'Ada'],
            server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'] + $server,
            files: ['photos' => [$file]],
        ));
    };
    $huge = ['CONTENT_LENGTH' => (string) PHP_INT_MAX];
    [$content] = formsContent();
    $file = $send($content->paths, 'test-forms/echo', UPLOAD_ERR_INI_SIZE);
    $body = $send($content->paths, 'test-forms/echo', UPLOAD_ERR_OK, $huge);

    testPackages([new LargeBodyPackage()]);
    $paths = ContentFixture::create()->paths;
    $ownFile = $send($paths, 'large/contact', UPLOAD_ERR_INI_SIZE);
    $ownBody = (new Application(testContainer($paths)))->handle(Request::create('/api/large/contact', 'POST', server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x'] + $huge));

    expect($file->getStatusCode())->toBe(413)
        ->and($body->getStatusCode())->toBe(413)
        ->and($ownFile->getStatusCode())->toBe(422)
        ->and($ownFile->headers->get('Access-Control-Allow-Origin'))->toBe('*')
        ->and(json_decode((string) $ownFile->getContent(), true))->toBe(['path' => 'contact', 'refused' => ['photos'], 'fields' => ['name' => 'Ada']])
        ->and(json_decode((string) $ownBody->getContent(), true))->toBe(['path' => 'contact', 'refused' => [], 'fields' => []])
        ->and(json($send($paths, 'large/contact', UPLOAD_ERR_OK), 'handled'))->toBe(1);
});

it('reaches forms with the forms permission, apart from the content, reading and deleting only', function (): void {
    [$content, $form] = formsContent();
    $submission = formsSubmission($content->paths);
    $role = static fn(array $permissions, array $scope): Response => formsCall($content, 'roles.create', ['name' => 'Role ' . substr(md5(json_encode([$permissions, $scope], JSON_THROW_ON_ERROR)), 0, 8), 'permissions' => $permissions, 'scope' => $scope]);
    $act = static function (string $roleId, string $email, string $name, array $input) use ($content): Response {
        createUser($content->paths, $roleId, $email);

        return operation($content->paths, signIn($content->paths, $email), $name, array_filter($input, is_string(...), ARRAY_FILTER_USE_KEY));
    };
    $leads = jsonText($role(['forms.manage'], ['forms' => [['formId' => $form, 'actions' => ['read']]]]), 'role.id');
    $writers = jsonText($role(['content.manage'], ['models' => null, 'locales' => null]), 'role.id');

    expect(json($role(['forms.manage'], ['forms' => [['formId' => $form, 'actions' => ['edit']]]]), 'errors'))->toBe(['scope.forms' => 'invalid'])
        ->and(json($role(['forms.manage'], ['forms' => [['formId' => $content->newsModel, 'actions' => ['read']]]]), 'errors'))->toBe(['scope.forms' => 'unknown'])
        ->and(json($role(['content.manage'], ['models' => [['modelId' => $form, 'actions' => ['read']]], 'locales' => null]), 'errors'))->toBe(['scope.models' => 'unknown'])
        ->and(json($role(['forms.manage'], []), 'errors'))->toBe(['scope' => 'invalid'])
        ->and(json($act($leads, 'leads@example.com', 'records.list', ['modelId' => $form]), 'total'))->toBe(1)
        ->and($act($leads, 'leads2@example.com', 'records.get', ['id' => $submission])->getStatusCode())->toBe(200)
        ->and($act($leads, 'leads3@example.com', 'records.delete', ['id' => $submission])->getStatusCode())->toBe(403)
        ->and($act($leads, 'leads4@example.com', 'records.list', ['modelId' => $content->newsModel])->getStatusCode())->toBe(403)
        ->and($act($writers, 'writer@example.com', 'records.list', ['modelId' => $form])->getStatusCode())->toBe(403)
        ->and($act($writers, 'writer2@example.com', 'records.get', ['id' => $submission])->getStatusCode())->toBe(404);
});

it('calls a webhook for every model with each new submission', function (): void {
    testPackages([new FormsPackage()]);
    $hooks = Croon\Tests\Support\WebhookHarness::create();
    $form = jsonText($hooks->operation('models.create', ['apiKey' => 'contact', 'kind' => 'form', 'label' => 'Contact']), 'model.id');
    $hooks->operation('fields.create', ['modelId' => $form, 'apiKey' => 'name', 'type' => 'text', 'label' => 'Name']);
    $hooks->webhook(['name' => 'Everything new', 'url' => 'https://hooks.example.com/new', 'events' => ['record.created'], 'debounceSeconds' => 0]);
    $id = jsonText(formsRequest($hooks->content->paths, 'POST', '/contact', json_encode(['name' => 'Ada'], JSON_THROW_ON_ERROR)), 'id');
    // The submission queued its delivery on the real clock, which may be past the harness's frozen one.
    $hooks->clock->advance('PT1M');
    $hooks->deliver();

    expect($hooks->sentEvents()[0] ?? null)->toMatchArray(['event' => 'record.created', 'record' => ['id' => $id, 'model' => 'contact']]);
});

it('leaves forms’ submissions out of the content packages of someone who does not read every form', function (): void {
    [$content] = formsContent();
    formsSubmission($content->paths);
    $role = jsonText(formsCall($content, 'roles.create', ['name' => 'Builders', 'permissions' => ['schema.manage', 'content.manage', 'media.manage'], 'scope' => ['models' => null, 'locales' => null]]), 'role.id');
    createUser($content->paths, $role, 'builder@example.com');
    $session = signIn($content->paths, 'builder@example.com');
    $job = packageJobOf(operation($content->paths, $session, 'packages.create', ['type' => 'content', 'personalData' => true]));

    for ($batch = 0; in_array($job['state'] ?? null, ['checking', 'converting'], true) && $batch < 100; $batch++) {
        $job = packageJobOf(operation($content->paths, $session, 'packages.run', ['id' => $job['id'] ?? '']));
    }

    $report = $job['report'] ?? null;
    $file = is_array($report) && is_array($report['package'] ?? null) && is_string($report['package']['file'] ?? null) ? $report['package']['file'] : '';
    $zip = new ZipArchive();
    $opened = $zip->open($content->paths->storage('packages/' . $file));
    $everything = '';

    for ($index = 0; $opened === true && $index < $zip->numFiles; $index++) {
        $everything .= (string) $zip->getFromIndex($index);
    }

    expect($job['state'] ?? null)->toBe('done')
        ->and($opened)->toBeTrue()
        ->and($everything)->not->toContain('ada@example.com');
});

it('never puts the settings of packages in an export package, even with personal data', function (): void {
    [$content] = formsContent();
    formsSubmission($content->paths);
    formsCall($content, 'testForms.remember', ['note' => 'kept-on-this-installation']);
    $job = packageJobOf(formsCall($content, 'packages.create', ['type' => 'complete', 'personalData' => true, 'password' => 'a long package password', 'release' => false]));

    for ($batch = 0; in_array($job['state'] ?? null, ['checking', 'converting'], true) && $batch < 100; $batch++) {
        $job = packageJobOf(formsCall($content, 'packages.run', ['id' => $job['id'] ?? '']));
    }

    $report = $job['report'] ?? null;
    $file = is_array($report) && is_array($report['package'] ?? null) && is_string($report['package']['file'] ?? null) ? $report['package']['file'] : '';
    $zip = new ZipArchive();
    $opened = $zip->open($content->paths->storage('packages/' . $file));
    $everything = '';

    for ($index = 0; $opened === true && $index < $zip->numFiles; $index++) {
        $everything .= (string) $zip->getFromIndex($index);
    }

    expect($job['state'] ?? null)->toBe('done')
        ->and($everything)->toContain('ada@example.com')
        ->and($everything)->not->toContain('kept-on-this-installation')
        ->and($everything)->not->toContain('ext/test');
});

it('never lets a subject or Reply-To break out of its header', function (): void {
    [$content] = formsContent();
    formsMailSettings($content, 'https://cms.example.com');
    $mailer = new class implements Croon\Mail\Mailer {
        public string $raw = '';

        public function send(Croon\Mail\Message $message, Croon\Mail\MailSettings $settings): void
        {
            $this->raw = Croon\Mail\MimeMessage::from($message)->toString();
        }
    };
    $mail = (new Container($content->paths, mailer: $mailer, packages: testContainerPackages()))->extensionServices()->mail();
    $mail->send(['sales@example.com'], "New\r\nBcc: victim@example.com", 'Hola');

    expect($mailer->raw)->not->toMatch('/^Bcc:/m')
        ->and(fn() => $mail->send(['sales@example.com'], 'New', 'Hola', "ada@example.com\r\nBcc: victim@example.com"))->toThrow(ExtensionMailFailed::class);
});

/**
 * The job an operation answered with.
 *
 * @return array<mixed>
 */
function packageJobOf(Response $response): array
{
    $job = json($response, 'job');

    return is_array($job) ? $job : throw new LogicException('No job: ' . $response->getContent());
}
