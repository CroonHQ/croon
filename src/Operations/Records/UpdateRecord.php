<?php

declare(strict_types=1);

namespace Croon\Operations\Records;

use Croon\Auth\ContentAction;
use Croon\Content\ActorNames;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValues;
use Croon\Content\RecordWriteRules;
use Croon\Content\UniqueValues;
use Croon\Content\UploadedValues;
use Croon\Jobs\ConvertingModels;
use Croon\Media\AssetRepository;
use Croon\Media\Upload;
use Croon\Operations\Description;
use Croon\Operations\KeepsJsonObjects;
use Croon\Operations\OperationContext;
use Croon\Operations\PreparesAhead;
use Croon\Operations\Shape;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\LiveSchema;
use Croon\Support\JsonObjects;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

/**
 * Changes the draft of a record (`id`) as it was read at `version` (see
 * `RecordOperation::assertCurrent()`): only the `values` sent change, and
 * for translated fields only the languages sent, which must be languages
 * of the record (`unknown_locale` otherwise). Saving also drops languages
 * the project no longer has from the record's list. Values of languages
 * the actor may not edit must stay as they are. The site keeps showing
 * the published version until the record is published again, unless
 * `publish: true` publishes it in the same step: that needs the publish
 * action, and when a required value is missing the draft is still saved
 * and the answer lists what is missing in `publishErrors`. A model that
 * saves incomplete drafts accepts values below their minimums in drafts
 * and lists what publishing still needs (`incomplete`), as it does for a
 * model that needs every language and a record without each public one,
 * which is saved but not published. Instead of `values`, `valuesUpload`
 * names an upload of them (see `UploadedValues`), read before the change
 * and checked as `values` are, so an agent sends long values from a file
 * rather than retyping them. `response: "summary"` answers the record
 * without its values and the keys of those that changed.
 */
final readonly class UpdateRecord extends RecordOperation implements KeepsJsonObjects, PreparesAhead
{
    protected const array AGENT_DEFAULTS = ['response' => RecordResponse::Summary->value];

    public function __construct(
        LiveSchema $schema,
        RecordRepository $records,
        RecordValues $values,
        FieldTypes $types,
        UniqueValues $unique,
        ConvertingModels $converting,
        ActorNames $actors,
        AssetRepository $assets,
        RecordWriteRules $rules,
        private UploadedValues $uploaded,
    ) {
        parent::__construct($schema, $records, $values, $types, $unique, $converting, $actors, $assets, $rules);
    }

    public function name(): string
    {
        return 'records.update';
    }

    public function describe(): Description
    {
        return new Description(
            'Changes the draft of a record: only the values sent, inline or as a `valuesUpload`, change, and for translated fields only the languages sent. The site keeps the published version unless `publish` is true; `response: "summary"` answers without the values. To change a few words of a long value, use `records.patch` rather than sending the whole value again.',
            Shape::object([
                'id' => Shape::uuid('ID of the record.'),
                'version' => self::versionShape(true),
                'values' => Shape::map('Field values to change by field API name; the value of each field depends on its type (see https://croon.dev/docs/field-types). Required unless `valuesUpload` is sent.', Shape::any('Value of the field, see https://croon.dev/docs/field-types.'))->optional(),
                'valuesUpload' => Shape::string('Instead of `values`: ID of a finished upload started with `purpose: "values"` that holds them as a JSON object. Send long values this way, from a file, rather than retyping them; the upload is read once.')->optional(),
                'publish' => Shape::boolean('True to publish the record once saved, which needs the publish action. False by default.')->optional(),
                'response' => self::responseShape(),
            ]),
        );
    }

    public function parse(array $input): RecordValuesInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $values = JsonObjects::members($input['values'] ?? null);
        $upload = $input['valuesUpload'] ?? null;
        $publish = $input['publish'] ?? false;
        $response = RecordResponse::fromInput($input);
        $errors = [];

        try {
            $reader->validate();
        } catch (ValidationFailed $exception) {
            $errors = $exception->errors;
        }

        $version = self::version($input, true, $errors);

        if ($upload !== null) {
            if (! is_string($upload) || preg_match('/^' . Upload::ID_PATTERN . '$/D', $upload) !== 1) {
                $errors['valuesUpload'] = 'invalid';
            }

            if (array_key_exists('values', $input)) {
                $errors['values'] = 'exclusive';
            }
        } elseif (! is_array($values) || ($values !== [] && array_is_list($values))) {
            $errors['values'] = $values === null ? 'required' : 'invalid';
        }

        if (! is_bool($publish)) {
            $errors['publish'] = 'invalid';
        }

        if ($response === null) {
            $errors['response'] = 'invalid';
        }

        if ($errors !== [] || ! is_bool($publish) || $response === null || $version === null || ! (is_string($upload) || is_array($values))) {
            throw new ValidationFailed($errors);
        }

        return new RecordValuesInput((string) $id, $version, is_array($values) ? $values : [], $publish, is_string($upload) ? $upload : null, $response);
    }

    /**
     * Reads the values of `valuesUpload`, a file on disk, before the
     * transaction begins.
     */
    public function prepare(object $input, OperationContext $context): RecordValuesInput
    {
        assert($input instanceof RecordValuesInput);

        return $input->valuesUpload === null ? $input : $input->withValues($this->uploaded->read($input->valuesUpload, $context->actor->id));
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof RecordValuesInput);
        [$record, $model, $schema] = $this->load($input->targetId, $context, ContentAction::Edit);
        $this->assertCurrent($record, $input->version, $context);

        if ($input->publish) {
            self::authorize($context, $model->id, ContentAction::Publish);
        }

        return $this->saveValues($record, $model, $schema, $input->values, $input->publish, $input->response, $context);
    }
}
