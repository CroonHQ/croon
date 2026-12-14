<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\Permission;
use Croon\Jobs\FieldConversionJob;
use Croon\Operations\Description;
use Croon\Operations\Jobs\JobView;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\ValidationFailed;

/**
 * Starts converting a field (`modelId`, `id`) to another `type` with its
 * `settings`, or turning its translation on or off (`localized`, with
 * `fromLocale` to choose the language kept when turning it off, or
 * `copyToAll` to copy the shared value to every language when turning it
 * on): creates a job that first checks what the conversion would do to
 * each record. Nothing changes until the check is confirmed
 * (`jobs.confirm`); `jobs.run` processes it batch by batch.
 */
final readonly class ConvertField implements Operation
{
    public function __construct(private FieldConversionJob $conversions) {}

    public function name(): string
    {
        return 'fields.convert';
    }

    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts a job that converts a field to another type, or turns its translation on or off, after checking what it would do to each record; nothing changes until `jobs.confirm` and `jobs.run`. Send either `type` and `settings`, or `localized` with its options, never both.',
            Shape::object([
                'modelId' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits.'),
                'id' => Shape::string('ID of the field, `f_` followed by 12 lowercase letters or digits.'),
                'type' => Shape::string('API name of the type to convert to; required unless `localized` is sent. See https://croon.dev/docs/models › Converting fields.')->optional(),
                'settings' => Shape::any('Settings of the new type; see https://croon.dev/docs/field-types.')->optional(),
                'localized' => Shape::boolean('Turns translation of the field on or off instead of changing its type.')->optional(),
                'fromLocale' => Shape::string('Language code whose value is kept when translation is turned off.')->optional(),
                'copyToAll' => Shape::boolean('When translation is turned on, copies the shared value to every language. False by default.')->optional(),
            ]),
        );
    }

    public function parse(array $input): SchemaInput
    {
        $parsed = SchemaInput::from($input, ['modelId' => SchemaInput::MODEL_ID, 'id' => SchemaInput::FIELD_ID]);
        $data = $parsed->data;
        $errors = [];
        $translation = array_key_exists('localized', $data);
        $known = $translation ? ['localized', 'fromLocale', 'copyToAll'] : ['type', 'settings'];

        if ($translation) {
            foreach (['localized' => is_bool(...), 'fromLocale' => is_string(...), 'copyToAll' => is_bool(...)] as $key => $valid) {
                if (array_key_exists($key, $data) && ! $valid($data[$key])) {
                    $errors[$key] = 'invalid';
                }
            }
        } elseif (! is_string($data['type'] ?? null) || $data['type'] === '') {
            $errors['type'] = ($data['type'] ?? null) === null ? 'required' : 'invalid';
        }

        foreach (array_keys($data) as $key) {
            if (! in_array($key, $known, true)) {
                $errors[(string) $key] = 'unknown';
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $parsed;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SchemaInput);
        $data = $input->data;

        if (is_bool($data['localized'] ?? null)) {
            $job = $this->conversions->startTranslation(
                $input->id('modelId'),
                $input->id('id'),
                $data['localized'],
                is_string($data['fromLocale'] ?? null) ? $data['fromLocale'] : null,
                ($data['copyToAll'] ?? false) === true,
                $context->actor->id,
            );

            return ['job' => JobView::of($job, $context->actor->access)];
        }

        $type = $data['type'] ?? null;
        $job = $this->conversions->start(
            $input->id('modelId'),
            $input->id('id'),
            is_string($type) ? $type : '',
            $data['settings'] ?? [],
            $context->actor->id,
        );

        return ['job' => JobView::of($job, $context->actor->access)];
    }
}
