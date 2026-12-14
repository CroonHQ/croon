<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Schema\FieldTypes\AlwaysAnswered;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\MediaType;
use Croon\Validation\ValidationFailed;

/**
 * Turns decoded JSON (a schema file, or operation input of the same shape)
 * into models and fields, checking every value. Error keys follow the JSON
 * shape, such as `fields.2.settings.options`.
 *
 * Schema files written before validations and presentation existed are
 * read too (`file()`): a field's top-level `help` and its `maxLength`,
 * `min`, and `max` settings (of the types that had them) move to their
 * current places, and the next save writes the current form. Operation input (`model()`, `field()`) must use
 * the current form.
 */
final readonly class SchemaReader
{
    public const int MAXIMUM_LABEL_LENGTH = 100;

    public const int MAXIMUM_TEXT_LENGTH = 500;

    /** The properties a field may have. */
    private const array FIELD_KEYS = ['id', 'apiKey', 'type', 'label', 'required', 'localized', 'default', 'settings', 'validations', 'presentation', 'condition', 'generation'];

    public function __construct(
        private FieldTypes $types,
    ) {}

    public function types(): FieldTypes
    {
        return $this->types;
    }

    /**
     * A model as stored in a schema file, in the current form or an earlier
     * one. A field whose type no loaded package provides is kept as it is
     * stored (see `missingField()`).
     *
     * @param  array<mixed>  $data
     *
     * @throws ValidationFailed
     */
    public function file(array $data): Model
    {
        return $this->readModel($data, acceptsLegacy: true);
    }

    /**
     * A model in the current form, such as operation input. Its fields are
     * those it already has, so a field whose type is missing is kept, as
     * when its file is read.
     *
     * @param  array<mixed>  $data
     *
     * @throws ValidationFailed
     */
    public function model(array $data): Model
    {
        return $this->readModel($data, acceptsLegacy: false);
    }

    /**
     * A field in the current form, such as operation input; its type must
     * be one this installation provides, and a type that is always answered
     * (`AlwaysAnswered`) cannot be required.
     *
     * @param  array<mixed>  $data
     *
     * @throws ValidationFailed
     */
    public function field(array $data): Field
    {
        $field = $this->readField($data, acceptsLegacy: false, acceptsMissing: false);

        // Read from schema files as written, a yes or no can no longer be made required.
        if ($field->required && $this->types->find($field->type) instanceof AlwaysAnswered) {
            throw new ValidationFailed(['required' => 'unsupported']);
        }

        return $field;
    }

    /**
     * @param  array<mixed>  $data
     *
     * @throws ValidationFailed
     */
    private function readModel(array $data, bool $acceptsLegacy): Model
    {
        $errors = [];
        $id = self::string($data, 'id', $errors);
        $apiKey = self::string($data, 'apiKey', $errors);
        $kind = ModelKind::tryFrom(self::string($data, 'kind', $errors));
        $label = trim(self::string($data, 'label', $errors));
        $description = trim(self::string($data, 'description', $errors));
        $publicRead = array_key_exists('publicRead', $data) ? $data['publicRead'] : false;
        // Blocks and forms have none of the options of content: what they
        // hold is published, checked, and exported with the record that
        // holds it, or never published at all.
        $plain = $kind === ModelKind::Block || $kind === ModelKind::Form;

        // A form's submissions are never served.
        if (! is_bool($publicRead) || ($kind === ModelKind::Form && $publicRead)) {
            $errors['publicRead'] = 'invalid';
        }

        $newRecordLocales = array_key_exists('newRecordLocales', $data)
            ? NewRecordLocales::tryFrom(is_string($data['newRecordLocales']) ? $data['newRecordLocales'] : '')
            : NewRecordLocales::All;

        // Blocks live inside other records: they have no languages of their own.
        if ($newRecordLocales === null || ($plain && array_key_exists('newRecordLocales', $data))) {
            $errors['newRecordLocales'] = 'invalid';
        }

        $publishOnSave = array_key_exists('publishOnSave', $data) ? $data['publishOnSave'] : false;

        // Blocks are published with the record that holds them.
        if (! is_bool($publishOnSave) || ($plain && array_key_exists('publishOnSave', $data))) {
            $errors['publishOnSave'] = 'invalid';
        }

        $incompleteDrafts = array_key_exists('incompleteDrafts', $data) ? $data['incompleteDrafts'] : false;

        // Blocks are checked with the record that holds them.
        if (! is_bool($incompleteDrafts) || ($plain && array_key_exists('incompleteDrafts', $data))) {
            $errors['incompleteDrafts'] = 'invalid';
        }

        $allLocalesRequired = array_key_exists('allLocalesRequired', $data) ? $data['allLocalesRequired'] : false;

        if (! is_bool($allLocalesRequired) || ($plain && array_key_exists('allLocalesRequired', $data))) {
            $errors['allLocalesRequired'] = 'invalid';
        } elseif ($allLocalesRequired && $newRecordLocales === NewRecordLocales::Primary) {
            // New records of a model that needs every language start with all of them.
            $errors['newRecordLocales'] = 'invalid';
        }

        $personalData = array_key_exists('personalData', $data) ? $data['personalData'] : false;

        // Blocks are exported with the record that holds them; forms always hold personal data.
        if (! is_bool($personalData) || ($plain && array_key_exists('personalData', $data))) {
            $errors['personalData'] = 'invalid';
        }

        if (preg_match(Ids::MODEL_PATTERN, $id) !== 1) {
            $errors['id'] ??= 'invalid';
        }

        if (! ApiName::isValid($apiKey)) {
            $errors['apiKey'] ??= $apiKey === '' ? 'required' : 'invalid';
        }

        if ($kind === null) {
            $errors['kind'] ??= 'invalid';
        }

        $errors += self::labelErrors($label, $description);
        $fields = array_key_exists('fields', $data) ? $data['fields'] : [];
        $model = null;

        if (! is_array($fields) || ! array_is_list($fields)) {
            $errors['fields'] = 'invalid';
        } elseif ($kind !== null) {
            $model = new Model(
                $id,
                $apiKey,
                $kind,
                $label,
                $description,
                publicRead: $publicRead === true,
                newRecordLocales: $newRecordLocales ?? NewRecordLocales::All,
                publishOnSave: $publishOnSave === true,
                incompleteDrafts: $incompleteDrafts === true,
                allLocalesRequired: $allLocalesRequired === true,
                personalData: $personalData === true,
            );

            foreach ($fields as $index => $field) {
                try {
                    $model = $model->withField($this->readField(is_array($field) ? $field : [], $acceptsLegacy, acceptsMissing: true));
                } catch (ValidationFailed $exception) {
                    foreach ($exception->errors as $key => $code) {
                        $errors["fields.{$index}.{$key}"] = $code;
                    }
                }
            }

            if ($errors === []) {
                $model = $this->arrangement($model, $data, $errors);
            }
        }

        $errors += self::unknownKeys($data, ['id', 'apiKey', 'kind', 'label', 'description', 'publicRead', 'newRecordLocales', 'publishOnSave', 'incompleteDrafts', 'allLocalesRequired', 'personalData', 'titleField', 'previewImageField', 'fields', 'layout', 'listColumns', 'defaultOrder', 'seoFallbacks']);

        if ($errors !== [] || $model === null) {
            throw new ValidationFailed($errors);
        }

        return $model;
    }

    /**
     * @param  array<mixed>  $data
     *
     * @throws ValidationFailed
     */
    private function readField(array $data, bool $acceptsLegacy, bool $acceptsMissing): Field
    {
        $errors = [];
        $typeName = self::string($data, 'type', $errors);
        $type = $this->types->find($typeName);

        // Croon always writes a field's editor, so one without it was written
        // by hand, where a type nobody provides is a mistake.
        $presentation = $data['presentation'] ?? null;

        if ($type === null && $acceptsMissing && preg_match(FieldTypes::NAME_PATTERN, $typeName) === 1 && is_array($presentation) && is_string($presentation['editor'] ?? null)) {
            return $this->missingField($data);
        }

        if ($type !== null && $acceptsLegacy) {
            $data = $this->upgradeLegacyField($data, $type);
        }

        $id = self::string($data, 'id', $errors);
        $apiKey = self::string($data, 'apiKey', $errors);
        $label = trim(self::string($data, 'label', $errors));
        // Optional properties may be left out, but not set to null.
        $required = array_key_exists('required', $data) ? $data['required'] : false;
        $localized = array_key_exists('localized', $data) ? $data['localized'] : false;
        $default = $data['default'] ?? null;
        $settingsInput = array_key_exists('settings', $data) ? $data['settings'] : [];
        $settings = [];
        $validations = [];
        $presentation = null;

        if (preg_match(Ids::FIELD_PATTERN, $id) !== 1) {
            $errors['id'] ??= 'invalid';
        }

        if (! ApiName::isValid($apiKey)) {
            $errors['apiKey'] ??= $apiKey === '' ? 'required' : 'invalid';
        } elseif (in_array($apiKey, ApiName::RESERVED_FIELD_NAMES, true)) {
            $errors['apiKey'] = 'reserved';
        }

        $errors += self::labelErrors($label);

        foreach (['required' => $required, 'localized' => $localized] as $key => $value) {
            if (! is_bool($value)) {
                $errors[$key] = 'invalid';
            }
        }

        if ($type === null) {
            $errors['type'] ??= $typeName === '' ? 'required' : 'invalid';
        } elseif (! is_array($settingsInput)) {
            $errors['settings'] = 'invalid';
        } else {
            try {
                $settings = $type->normalizeSettings($settingsInput);
            } catch (ValidationFailed $exception) {
                foreach ($exception->errors as $key => $code) {
                    $errors["settings.{$key}"] = $code;
                }

                $settings = null;
            }

            // Validations and the default are checked against valid settings only.
            if ($settings !== null) {
                try {
                    $validations = $this->types->validations()->normalize($data['validations'] ?? [], $type, $settings);

                    // A default is checked like any value, so it can never be
                    // one the field would refuse. Uniqueness compares records,
                    // which a default is not. It is stored as values are
                    // (sanitized HTML, for example).
                    if ($default !== null && (! $type->acceptsDefault() || $type->validate($default, $settings) !== null)) {
                        $errors['default'] = 'invalid';
                    } elseif ($default !== null) {
                        $default = $type->normalizeValue($default, $settings);

                        if ($default !== null && $this->types->validations()->check($default, $validations) !== null) {
                            $errors['default'] = 'invalid';
                        } elseif ($default !== null && array_key_exists('unique', $validations)) {
                            // Every new record would start with the same value.
                            $errors['default'] = 'unique_default';
                        }
                    }
                } catch (ValidationFailed $exception) {
                    $errors += $exception->errors;
                }

                // The editors a field offers depend on its settings.
                try {
                    $presentation = Presentation::read($data['presentation'] ?? [], $type, $settings);
                } catch (ValidationFailed $exception) {
                    $errors += $exception->errors;
                }
            }
        }

        $condition = self::condition($data, $errors);
        $generation = self::generation($data, $errors);
        $errors += self::unknownKeys($data, self::FIELD_KEYS);

        if ($errors !== [] || $type === null || $settings === null || $presentation === null) {
            throw new ValidationFailed($errors);
        }

        return new Field($id, $apiKey, $typeName, $label, (bool) $required, (bool) $localized, $default, $settings, $validations, $presentation, $condition, $generation);
    }

    /**
     * A field whose type no loaded package provides, such as one of Pro's
     * once Pro is removed: its settings, validations, default, and
     * presentation are kept as stored, unchecked, so the schema stays valid
     * and the field works again when its type is back. Their shapes are
     * still checked, so writing the field back changes nothing.
     *
     * @param  array<mixed>  $data
     *
     * @throws ValidationFailed
     */
    private function missingField(array $data): Field
    {
        $errors = [];
        $id = self::string($data, 'id', $errors);
        $apiKey = self::string($data, 'apiKey', $errors);
        $label = trim(self::string($data, 'label', $errors));
        $required = $data['required'] ?? false;
        $localized = $data['localized'] ?? false;
        $settings = $data['settings'] ?? [];
        $validations = $data['validations'] ?? [];
        $presentation = null;

        if (preg_match(Ids::FIELD_PATTERN, $id) !== 1) {
            $errors['id'] ??= 'invalid';
        }

        if (! ApiName::isValid($apiKey)) {
            $errors['apiKey'] ??= $apiKey === '' ? 'required' : 'invalid';
        }

        $errors += self::labelErrors($label);

        foreach (['required' => $required, 'localized' => $localized] as $key => $value) {
            if (! is_bool($value)) {
                $errors[$key] = 'invalid';
            }
        }

        foreach (['settings' => $settings, 'validations' => $validations] as $key => $value) {
            if (! is_array($value) || ($value !== [] && array_is_list($value))) {
                $errors[$key] = 'invalid';
            }
        }

        try {
            $presentation = Presentation::read($data['presentation'] ?? [], null, []);
        } catch (ValidationFailed $exception) {
            $errors += $exception->errors;
        }

        $condition = self::condition($data, $errors);
        $generation = self::generation($data, $errors);
        $errors += self::unknownKeys($data, self::FIELD_KEYS);

        if ($errors !== [] || ! is_array($settings) || ! is_array($validations) || $presentation === null) {
            throw new ValidationFailed($errors);
        }

        /** @var array<string, mixed> $settings */
        /** @var array<string, mixed> $validations */
        return new Field($id, $apiKey, self::string($data, 'type', $errors), $label, $required === true, $localized === true, $data['default'] ?? null, $settings, $validations, $presentation, $condition, $generation);
    }

    /**
     * The record title (a field whose type can be one), the preview image
     * (a media or gallery field), the layout, the list columns, the default
     * order (collections only), and the SEO fallbacks (not for blocks) of a
     * model whose fields are readable.
     *
     * @param  array<mixed>  $data
     * @param  array<string, string>  $errors
     */
    private function arrangement(Model $model, array $data, array &$errors): Model
    {
        $layout = new Layout();
        $titleField = array_key_exists('titleField', $data) ? $data['titleField'] : null;

        $layoutData = array_key_exists('layout', $data) ? $data['layout'] : [];

        // No layout, or an empty one, means the fields' own order; null is refused.
        if ($layoutData !== []) {
            try {
                $layout = Layout::read($layoutData, array_map(static fn(Field $field): string => $field->id, $model->fields));
            } catch (ValidationFailed $exception) {
                $errors += $exception->errors;
            }
        }

        if (array_key_exists('titleField', $data)) {
            $field = is_string($titleField) ? $model->field($titleField) : null;

            if ($field === null) {
                $errors['titleField'] = is_string($titleField) ? 'unknown_field' : 'invalid';
            } elseif ($this->types->provides($field) && $this->types->find($field->type)?->canBeTitle() !== true) {
                $errors['titleField'] = 'invalid';
            }
        }

        $listColumns = null;

        if (array_key_exists('listColumns', $data)) {
            try {
                $listColumns = ListColumns::read($data['listColumns'], $model, $this->types);
            } catch (ValidationFailed $exception) {
                $errors += $exception->errors;
            }
        }

        $previewImageField = array_key_exists('previewImageField', $data) ? $data['previewImageField'] : null;

        if (array_key_exists('previewImageField', $data)) {
            $field = is_string($previewImageField) ? $model->field($previewImageField) : null;

            if ($field === null) {
                $errors['previewImageField'] = is_string($previewImageField) ? 'unknown_field' : 'invalid';
            } elseif ($model->kind === ModelKind::Block || $model->kind->holdsSubmissions() || ($this->types->provides($field) && ! $this->types->find($field->type) instanceof MediaType)) {
                $errors['previewImageField'] = 'invalid';
            }
        }

        $defaultOrder = null;

        if (array_key_exists('defaultOrder', $data)) {
            try {
                $defaultOrder = DefaultOrder::read($data['defaultOrder'], $model, $this->types);
            } catch (ValidationFailed $exception) {
                $errors += $exception->errors;
            }

            // Only collections list their records.
            if ($model->kind !== ModelKind::Collection) {
                $errors['defaultOrder'] = 'invalid';
            }
        }

        $seoFallbacks = null;

        if (array_key_exists('seoFallbacks', $data)) {
            try {
                $seoFallbacks = SeoFallbacks::orNull(SeoFallbacks::read($data['seoFallbacks'], $model, $this->types));
            } catch (ValidationFailed $exception) {
                $errors += $exception->errors;
            }

            // Blocks and forms have no page of their own.
            if ($model->kind === ModelKind::Block || $model->kind->holdsSubmissions()) {
                $errors['seoFallbacks'] = 'invalid';
            }
        }

        return new Model(
            $model->id,
            $model->apiKey,
            $model->kind,
            $model->label,
            $model->description,
            $model->fields,
            $model->publicRead,
            is_string($titleField) ? $titleField : null,
            $layout,
            $listColumns,
            $model->newRecordLocales,
            $model->publishOnSave,
            $model->incompleteDrafts,
            $model->allLocalesRequired,
            is_string($previewImageField) ? $previewImageField : null,
            $defaultOrder,
            $seoFallbacks,
            $model->personalData,
        );
    }

    /**
     * Moves properties of fields written before validations and presentation
     * existed to their current places, unless those are already set: `help`
     * into `presentation`, the `maxLength` setting of a text or long text
     * into a `length` validation, and the `min` and `max` settings of a
     * number into a `range` validation. Other types never had those
     * settings: one of a package may have its own by the same name.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function upgradeLegacyField(array $data, FieldType $type): array
    {
        $presentation = $data['presentation'] ?? [];

        if (array_key_exists('help', $data) && is_array($presentation) && ! array_key_exists('help', $presentation)) {
            $data['presentation'] = ['help' => $data['help']] + $presentation;
        }

        unset($data['help']);

        $settings = $data['settings'] ?? null;
        $validations = $data['validations'] ?? [];

        if (! is_array($settings) || ! is_array($validations)) {
            return $data;
        }

        $legacy = match ($type->name()) {
            'text', 'longText' => ['length' => ['max' => 'maxLength']],
            'number' => ['range' => ['min' => 'min', 'max' => 'max']],
            default => [],
        };

        foreach ($legacy as $validation => $keys) {
            $bounds = [];

            foreach ($keys as $bound => $setting) {
                if (array_key_exists($setting, $settings)) {
                    $bounds[$bound] = $settings[$setting];
                    unset($settings[$setting]);
                }
            }

            $bounds = array_filter($bounds, static fn(mixed $value): bool => $value !== null);

            if ($bounds !== [] && ! array_key_exists($validation, $validations)) {
                $validations[$validation] = $bounds;
            }
        }

        $data['settings'] = $settings;

        if ($validations !== []) {
            $data['validations'] = $validations;
        }

        return $data;
    }

    /**
     * The condition a field shows under, or null for none: left out, or
     * null, as operations send it to remove one.
     *
     * @param  array<mixed>  $data
     * @param  array<string, string>  $errors
     */
    private static function condition(array $data, array &$errors): ?Condition
    {
        if (($data['condition'] ?? null) === null) {
            return null;
        }

        try {
            return Condition::read($data['condition']);
        } catch (ValidationFailed $exception) {
            $errors += $exception->errors;

            return null;
        }
    }

    /**
     * How the field's value may be generated, or null for not: left out,
     * or null, as operations send it to remove it.
     *
     * @param  array<mixed>  $data
     * @param  array<string, string>  $errors
     */
    private static function generation(array $data, array &$errors): ?Generation
    {
        if (($data['generation'] ?? null) === null) {
            return null;
        }

        try {
            return Generation::read($data['generation']);
        } catch (ValidationFailed $exception) {
            $errors += $exception->errors;

            return null;
        }
    }

    /**
     * A label is required and short; a model's description may be longer.
     *
     * @return array<string, string>
     */
    private static function labelErrors(string $label, string $description = ''): array
    {
        $errors = [];

        if ($label === '') {
            $errors['label'] = 'required';
        } elseif (mb_strlen($label) > self::MAXIMUM_LABEL_LENGTH) {
            $errors['label'] = 'too_long';
        }

        if (mb_strlen($description) > self::MAXIMUM_TEXT_LENGTH) {
            $errors['description'] = 'too_long';
        }

        return $errors;
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $known
     * @return array<string, string>
     */
    private static function unknownKeys(array $data, array $known): array
    {
        $errors = [];

        foreach (array_keys($data) as $key) {
            if (! in_array($key, $known, true)) {
                $errors[(string) $key] = 'unknown';
            }
        }

        return $errors;
    }

    /**
     * The text at `$key`, or '' when it is missing; a value of another type
     * is recorded as invalid.
     *
     * @param  array<mixed>  $data
     * @param  array<string, string>  $errors
     */
    private static function string(array $data, string $key, array &$errors): string
    {
        $value = $data[$key] ?? '';

        if (! is_string($value)) {
            $errors[$key] = 'invalid';

            return '';
        }

        return $value;
    }
}
