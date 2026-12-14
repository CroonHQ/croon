<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Content\Record;
use Croon\Content\RecordChange;
use Croon\Content\RecordChangeKind;
use Croon\Extension\Extension;
use Croon\Extension\ExtensionServices;
use Croon\Extension\PrivateFile;
use Croon\Extension\PublicAnswer;
use Croon\Extension\PublicEndpoint;
use Croon\Extension\PublicRequest;
use Croon\Extension\PublicServices;
use Croon\Extension\PublicUpload;
use Croon\Extension\RecordWatcher;
use Croon\Extension\Registry;
use Croon\Extension\SubmissionRefused;
use Croon\Schema\Field;
use Croon\Schema\ModelKind;
use RuntimeException;

/**
 * A package that enables forms as Pro does, with a public endpoint at
 * `/api/test-forms` that serves a form's fields (GET `{apiKey}`) and takes
 * its submissions (POST `{apiKey}`, JSON or multipart, at most three per
 * address and form in an hour, keeping the files it gets as private
 * files, whose IDs it puts in the values), echoes what it was sent
 * (`echo`), sends a kept file (`file/{id}`) or one no longer on disk
 * (`ghost`), and fails (`boom`). It records the record changes it is told
 * of in `$changes`, deletes the files a deleted record names, and those a
 * replaced record no longer names, and adds `testForms.remember`, which
 * uses the services operations get, and a field type for forms alone,
 * `test.file`.
 */
final class FormsPackage implements Extension, PublicEndpoint, RecordWatcher
{
    public const string ENDPOINT = 'test-forms';

    /** @var list<string> kind and record ID of each change told */
    public static array $changes = [];

    public function register(Registry $registry): void
    {
        $registry->enableModelKind(ModelKind::Form);
        $registry->addFieldType(new FormFileType());
        $registry->addPublicEndpoint(self::ENDPOINT, $this);
        $registry->addRecordWatcher($this);
        $registry->addOperation(new RememberOperation());
    }

    public function recordChanged(RecordChange $change, ExtensionServices $services): void
    {
        self::$changes[] = $change->kind->value . ' ' . $change->record->id;
        $files = $services->files('test');
        $kept = $change->kind === RecordChangeKind::Deleted ? [] : self::fileIds($change->record);
        $named = $change->kind === RecordChangeKind::Deleted ? self::fileIds($change->record) : ($change->before === null ? [] : self::fileIds($change->before));

        foreach (array_diff($named, $kept) as $id) {
            $files->delete($id);
        }
    }

    /**
     * The text values of a record's draft, which may name kept files.
     *
     * @return list<string>
     */
    private static function fileIds(Record $record): array
    {
        return array_values(array_filter($record->draft, is_string(...)));
    }

    public function handle(PublicRequest $request, PublicServices $services): PublicAnswer
    {
        if ($request->path === 'boom') {
            throw new RuntimeException('The database password is hunter2.');
        }

        if (str_starts_with($request->path, 'file/')) {
            $file = $services->files('test')->open(substr($request->path, 5));

            return $file === null ? PublicAnswer::json(['error' => 'not_found'], 404) : PublicAnswer::file($file);
        }

        if ($request->path === 'ghost') {
            return PublicAnswer::file(new PrivateFile('01a22de6-0000-7000-8000-000000000000', 'gone.pdf', 'application/pdf', 3, '/nonexistent/croon-ghost'));
        }

        if ($request->path === 'echo') {
            return PublicAnswer::json([
                'method' => $request->method,
                'query' => $request->query,
                'json' => $request->json,
                'fields' => $request->fields,
                'files' => array_map(static fn(PublicUpload $file): array => ['field' => $file->field, 'name' => $file->name, 'type' => $file->type, 'size' => $file->size, 'readable' => is_file($file->path)], $request->files),
                'clientIp' => $request->clientIp,
                'header' => $request->header('x-test'),
            ], headers: ['Cache-Control' => 'private, max-age=5']);
        }

        $form = $services->schema()->modelByApiKey($request->path);

        if ($form === null || ! $form->kind->holdsSubmissions()) {
            return PublicAnswer::json(['error' => 'not_found'], 404);
        }

        if ($request->method !== 'POST') {
            return PublicAnswer::json(['fields' => array_map(static fn(Field $field): array => ['apiKey' => $field->apiKey, 'type' => $field->type, 'required' => $field->required], $form->fields)]);
        }

        $key = $form->id . '|' . $request->clientIp;
        $wait = $services->throttle()->retryAfter($key, 3, 3600);

        if ($wait !== null) {
            return PublicAnswer::json(['retryAfter' => $wait], 429);
        }

        $services->throttle()->hit($key);
        $values = $request->json ?? $request->fields;

        foreach ($request->files as $file) {
            $values[$file->field] = $services->files('test')->store($file->path, $file->name, $file->type);
        }

        try {
            return PublicAnswer::json(['ok' => true, 'id' => $services->records()->submit($form, $values)]);
        } catch (SubmissionRefused $refused) {
            return PublicAnswer::errors($refused->errors);
        }
    }
}
