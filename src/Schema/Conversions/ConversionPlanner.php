<?php

declare(strict_types=1);

namespace Croon\Schema\Conversions;

use Croon\Schema\DefaultOrder;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Generation;
use Croon\Schema\ListColumns;
use Croon\Schema\Model;
use Croon\Schema\Presentation;
use Croon\Schema\Schema;
use Croon\Validation\ValidationFailed;

/**
 * Works out what converting a field to another type does to the schema.
 * The field keeps its ID, API name, label, required, translation, and place
 * in the layout. Validations the target supports are kept and the others
 * dropped; an editor the target does not offer falls back to its first one;
 * the default value is converted like any value, or cleared when it cannot
 * be (or when the target forbids defaults or is unique). A model named
 * after the field goes back to the default title when the target cannot be
 * a title, a target that cannot be a list column leaves the model's list
 * columns, and settings of other fields that may no longer refer to it (the
 * source of a slug) are removed.
 *
 * Turning translation on or off is planned the same way (`planTranslation`):
 * the field keeps everything but `localized`, and its values move between
 * the shared and the translated shape.
 */
final readonly class ConversionPlanner
{
    /** Adjustments of a plan made only to convert the default value. */
    private const array NO_ADJUSTMENTS = ['validations' => [], 'editor' => null, 'default' => null, 'titleField' => false, 'references' => []];

    public function __construct(
        private FieldTypes $types,
        private Converters $converters,
    ) {}

    /**
     * Every type `$field` can be converted to.
     *
     * @return list<ConversionTarget>
     */
    public function targets(Field $field): array
    {
        return $this->types->provides($field) ? $this->converters->targets($field) : [];
    }

    /**
     * The target settings' references are checked against `$targetSchema`
     * when given: a migration converts on the applied schema, but its
     * target may name a model or field the same files add.
     *
     * @throws ValidationFailed `type: missing` for a field whose type is missing, `type: not_convertible` for a conversion that is not offered, `settings.*` for invalid target settings
     */
    public function plan(Schema $schema, Model $model, Field $field, string $type, mixed $settings, RecordModels $records, ?Schema $targetSchema = null): ConversionPlan
    {
        $this->assertProvided($field);
        $targetType = $this->types->find($type) ?? throw new ValidationFailed(['type' => $type === '' ? 'required' : 'invalid']);

        if (! is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            throw new ValidationFailed(['settings' => 'invalid']);
        }

        try {
            $normalized = $targetType->normalizeSettings($settings);
        } catch (ValidationFailed $exception) {
            throw new ValidationFailed(array_combine(
                array_map(static fn(string $key): string => "settings.{$key}", array_keys($exception->errors)),
                $exception->errors,
            ));
        }

        $converter = $this->converters->find($field, $type, $normalized) ?? throw new ValidationFailed(['type' => 'not_convertible']);
        [$validations, $dropped] = $this->validations($field, $targetType, $normalized);
        $editors = $targetType->editors($normalized);
        $editor = in_array($field->presentation->editor, $editors, true) ? $field->presentation->editor : $editors[0];
        // A prefix stays only on types that show one.
        $prefix = in_array($type, Presentation::PREFIX_TYPES, true) ? $field->presentation->prefix : '';
        $presentation = new Presentation($field->presentation->help, $field->presentation->placeholder, $editor, $field->presentation->width, $prefix);
        // Only a type whose value can be generated keeps how it is.
        $generation = in_array($type, Generation::TYPES, true) ? $field->generation : null;
        $to = new Field($field->id, $field->apiKey, $type, $field->label, $field->required, $field->localized, null, $normalized, $validations, $presentation, $field->condition, $generation);
        $draft = new ConversionPlan($model, $field, $to, self::NO_ADJUSTMENTS, $converter, $targetType);
        [$default, $defaultOutcome] = $this->default($draft, $targetType, $records);
        $to = new Field($field->id, $field->apiKey, $type, $field->label, $field->required, $field->localized, $default, $normalized, $validations, $presentation, $field->condition, $generation);
        [$converted, $references] = $this->model($model, $to, $targetType);
        $planned = $targetSchema === null ? $schema->withModel($converted) : self::withTarget($targetSchema, $converted, $to);
        $this->checkReferences($planned, $converted, $to);
        $this->checkConditions($planned, $converted, $to);

        return new ConversionPlan($converted, $field, $to, [
            'validations' => $dropped,
            'editor' => $editor === $field->presentation->editor ? null : ['from' => $field->presentation->editor, 'to' => $editor],
            'default' => $defaultOutcome?->value,
            'titleField' => $model->titleField === $field->id && $converted->titleField === null,
            'references' => $references,
        ], $converter, $targetType);
    }

    /**
     * Plans turning translation of `$field` on or off. Turning it off keeps
     * the value of `$fromLocale` (by default the primary language); turning
     * it on stores the shared value in the primary language, or in every
     * language with `$copyToAll`. Its default value stays: a translated
     * field's default fills the primary language of new records.
     *
     * @throws ValidationFailed `type: missing` for a field whose type is missing, `localized: not_convertible` when it already is as asked, `fromLocale: unknown_locale`, `fromLocale` or `copyToAll: unsupported` for the other direction, `localized` as the model's kind refuses it (a block's fields follow the field that holds them, a form's are never translated)
     */
    public function planTranslation(Schema $schema, Model $model, Field $field, bool $localized, ?string $fromLocale, bool $copyToAll): ConversionPlan
    {
        $this->assertProvided($field);
        $type = $this->types->find($field->type) ?? throw new ValidationFailed(['type' => 'invalid']);
        $errors = [];

        if ($field->localized === $localized) {
            $errors['localized'] = 'not_convertible';
        }

        if ($localized && $fromLocale !== null) {
            $errors['fromLocale'] = 'unsupported';
        }

        if (! $localized && $copyToAll) {
            $errors['copyToAll'] = 'unsupported';
        }

        if ($fromLocale !== null && ! in_array($fromLocale, $schema->localeCodes(), true)) {
            $errors['fromLocale'] ??= 'unknown_locale';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        $locales = $schema->localeCodes();
        $translation = $localized
            ? TranslationChange::on($copyToAll ? $locales : [$schema->primaryLocale()], $locales)
            : TranslationChange::off($fromLocale ?? $schema->primaryLocale(), $locales);
        $to = new Field($field->id, $field->apiKey, $field->type, $field->label, $field->required, $localized, $field->default, $field->settings, $field->validations, $field->presentation, $field->condition, $field->generation);
        $converted = $model->withField($to);
        $planned = $schema->withModel($converted);
        $this->checkReferences($planned, $converted, $to);
        $this->checkConditions($planned, $converted, $to);

        return new ConversionPlan($converted, $field, $to, [
            'validations' => [],
            'editor' => null,
            'default' => $field->default === null ? null : ValueOutcome::Kept->value,
            'titleField' => false,
            'references' => [],
        ], null, $type, $translation);
    }

    /**
     * The validations of `$field` the target supports with its settings, and
     * the names of those it drops.
     *
     * @param  array<string, mixed>  $settings
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    private function validations(Field $field, FieldType $type, array $settings): array
    {
        $kept = [];
        $dropped = [];

        foreach ($field->validations as $name => $config) {
            try {
                $kept += $this->types->validations()->normalize([$name => $config], $type, $settings);
            } catch (ValidationFailed) {
                $dropped[] = $name;
            }
        }

        return [$kept, $dropped];
    }

    /**
     * The default value converted like stored values, and what happened to
     * it; cleared when the target takes no default, is unique, or its
     * validations refuse the converted value.
     *
     * @return array{0: mixed, 1: ValueOutcome|null}
     */
    private function default(ConversionPlan $plan, FieldType $type, RecordModels $records): array
    {
        if ($plan->from->default === null) {
            return [null, null];
        }

        if (! $type->acceptsDefault() || $plan->to->hasValidation('unique')) {
            return [null, ValueOutcome::Cleared];
        }

        $converted = $plan->convertValue($plan->from->default, $records);

        if ($converted->value === null || $this->types->validations()->check($converted->value, $plan->to->validations) !== null) {
            return [null, ValueOutcome::Cleared];
        }

        return [$converted->value, $converted->outcome];
    }

    /**
     * The model with the converted field, its title, list columns, default
     * order, SEO fallbacks, and the settings of other fields adjusted, and
     * the settings removed. The conditions that name the field are removed
     * too: what they control shows always. Media fields are never
     * converted, so the preview image stays.
     *
     * @return array{0: Model, 1: list<array{field: string, setting: string}>}
     */
    private function model(Model $model, Field $to, FieldType $type): array
    {
        $fields = [];
        $removed = [];

        foreach ($model->fields as $field) {
            if ($field->id === $to->id) {
                $fields[] = $to;

                continue;
            }

            $fieldType = $this->types->find($field->type);
            $settings = $field->settings;

            foreach ($fieldType?->referencedFields($field->settings) ?? [] as $setting => $target) {
                if ($target === $to->id && $fieldType?->canReferenceField($to->type) !== true) {
                    unset($settings[$setting]);
                    $removed[] = ['field' => $field->id, 'setting' => $setting];
                }
            }

            $fields[] = $settings === $field->settings ? $field : $field->withSettings($settings);
        }

        $titleField = $model->titleField === $to->id && ! $type->canBeTitle() ? null : $model->titleField;
        $listColumns = ListColumns::fits($model, $type) ? $model->listColumns : $model->listColumns?->without($to->id);

        $defaultOrder = $model->defaultOrder?->uses($to->id) === true && ! DefaultOrder::sortable($to, $this->types) ? null : $model->defaultOrder;
        $seoFallbacks = $model->seoFallbacks?->fitting($to, $this->types);

        return [(new Model(
            $model->id,
            $model->apiKey,
            $model->kind,
            $model->label,
            $model->description,
            $fields,
            $model->publicRead,
            $titleField,
            $model->layout,
            $listColumns,
            $model->newRecordLocales,
            $model->publishOnSave,
            $model->incompleteDrafts,
            $model->allLocalesRequired,
            $model->previewImageField,
            $defaultOrder,
            $seoFallbacks,
            $model->personalData,
        ))->withoutConditionsOn($to->id), $removed];
    }

    /**
     * `$schema` with the converted field in its own version of the model,
     * which may have fields the schema converted on lacks; the converted
     * model when it has none.
     */
    private static function withTarget(Schema $schema, Model $converted, Field $to): Schema
    {
        $own = $schema->model($converted->id);

        if ($own === null) {
            return $schema->withModel($converted);
        }

        try {
            return $schema->withModel($own->withField($to));
        } catch (ValidationFailed) {
            return $schema->withModel($converted);
        }
    }

    /**
     * The target's own settings may name models and fields (a relation's
     * models, a slug's source): they must exist and be of a kind it accepts.
     * The target must also keep the rules of its model's kind: a form
     * takes only types that fit forms, and other models no type made for
     * forms alone.
     *
     * @throws ValidationFailed
     */
    private function checkReferences(Schema $schema, Model $model, Field $to): void
    {
        $errors = [];

        foreach ($schema->brokenReferences($this->types) as $broken) {
            if (self::isField($broken, $model, $to)) {
                $errors[$broken['key']] = 'invalid_reference';
            }
        }

        foreach ($schema->kindProblems($this->types) as $problem) {
            if (self::isField($problem, $model, $to)) {
                $errors[$problem['key']] ??= $problem['code'];
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
    }

    /**
     * Whether a problem the schema found is about the field `$field` of
     * `$model`.
     *
     * @param  array{model: Model, index: int}  $problem
     */
    private static function isField(array $problem, Model $model, Field $field): bool
    {
        return $problem['model']->id === $model->id && ($problem['model']->fields[$problem['index']]->id ?? null) === $field->id;
    }

    /**
     * The conditions of the converted model must still hold (see
     * `Schema::conditionProblems()`), such as a translated controller's
     * once its translation changes, so a conversion that would break one
     * is refused before any record is rewritten: on the field itself
     * (`condition`), or on the field or group that has it
     * (`models.post.fields.summary.condition`).
     *
     * @throws ValidationFailed
     */
    private function checkConditions(Schema $schema, Model $model, Field $to): void
    {
        $errors = [];

        foreach ($schema->conditionProblems($this->types) as ['model' => $owner, 'target' => $target, 'path' => $path, 'key' => $key, 'code' => $code]) {
            if ($owner->id !== $model->id) {
                continue;
            }

            $place = match (true) {
                $target instanceof Field && $target->id === $to->id => $key,
                $target instanceof Field => "models.{$model->apiKey}.fields.{$target->apiKey}.{$key}",
                default => "models.{$model->apiKey}.{$path}.{$key}",
            };
            $errors[$place] = $code;
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
    }

    /**
     * A field whose type is missing is locked: its values cannot be
     * rewritten until its type is back.
     *
     * @throws ValidationFailed `type: missing`
     */
    private function assertProvided(Field $field): void
    {
        if (! $this->types->provides($field)) {
            throw new ValidationFailed(['type' => 'missing']);
        }
    }
}
