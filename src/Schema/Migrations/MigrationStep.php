<?php

declare(strict_types=1);

namespace Croon\Schema\Migrations;

use Croon\Schema\CanonicalJson;
use Croon\Schema\Field;
use Croon\Schema\Ids;
use Croon\Schema\Locales;
use Croon\Schema\Model;
use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * One step of a schema migration: what happens to the stored content of
 * one field or model, with the definition it expects before (`from`) and
 * the one it leaves (`to`), so another installation can tell whether its
 * applied schema is the one the step was made for.
 *
 * - `convertField`: `modelId`, `fieldId`, `from`, `to` (fields as their
 *   model file has them), and the conversion's `type` and `settings`.
 * - `translateField`: `modelId`, `fieldId`, `from`, `to`, and the options
 *   of turning translation on or off: `localized`, `fromLocale`, `copyToAll`.
 * - `deleteModel`: `modelId`, `apiKey`, and `from` (the model's file).
 *
 * Definitions are kept as written (a `Field` or `Model` when made here,
 * their decoded JSON when read), so a file is written in the canonical
 * form of the schema files and read back as data.
 */
final readonly class MigrationStep implements JsonSerializable
{
    /**
     * @param  Field|Model|array<string, mixed>  $from
     * @param  Field|array<string, mixed>|null  $to  fields as data come from files or a job's input
     * @param  array<string, mixed>  $options  `type` and `settings`, or `localized`, `fromLocale`, and `copyToAll`
     */
    private function __construct(
        public MigrationStepKind $kind,
        public string $modelId,
        public ?string $fieldId,
        public ?string $apiKey,
        private Field|Model|array $from,
        private Field|array|null $to,
        public array $options,
    ) {}

    /**
     * @param  array<string, mixed>  $from  the field before, as `Field::toArray()` gives it
     * @param  array<string, mixed>  $settings  the target's normalized settings
     */
    public static function convertField(string $modelId, array $from, Field $to, string $type, array $settings): self
    {
        return new self(MigrationStepKind::ConvertField, $modelId, $to->id, null, $from, $to, ['type' => $type, 'settings' => (object) $settings]);
    }

    /**
     * @param  array<string, mixed>  $from  the field before, as `Field::toArray()` gives it
     */
    public static function translateField(string $modelId, array $from, Field $to, ?string $fromLocale, bool $copyToAll): self
    {
        return new self(MigrationStepKind::TranslateField, $modelId, $to->id, null, $from, $to, ['localized' => $to->localized, 'fromLocale' => $fromLocale, 'copyToAll' => $copyToAll]);
    }

    public static function deleteModel(Model $model): self
    {
        return new self(MigrationStepKind::DeleteModel, $model->id, null, $model->apiKey, $model, null, []);
    }

    /**
     * Reads a step from a migration file.
     *
     * @throws ValidationFailed with keys under `steps.{$index}`
     */
    public static function read(mixed $data, int $index): self
    {
        $prefix = "steps.{$index}";

        if (! is_array($data)) {
            throw new ValidationFailed([$prefix => 'invalid']);
        }

        $kind = MigrationStepKind::tryFrom(is_string($data['kind'] ?? null) ? $data['kind'] : '');
        $errors = [];
        $text = static fn(string $key, string $pattern): string => is_string($data[$key] ?? null) && preg_match($pattern, $data[$key]) === 1 ? $data[$key] : '';
        $modelId = $text('modelId', Ids::MODEL_PATTERN);

        if ($kind === null) {
            throw new ValidationFailed(["{$prefix}.kind" => 'invalid']);
        }

        if ($modelId === '') {
            $errors["{$prefix}.modelId"] = 'invalid';
        }

        $known = match ($kind) {
            MigrationStepKind::ConvertField => ['kind', 'modelId', 'fieldId', 'from', 'to', 'type', 'settings'],
            MigrationStepKind::TranslateField => ['kind', 'modelId', 'fieldId', 'from', 'to', 'localized', 'fromLocale', 'copyToAll'],
            MigrationStepKind::DeleteModel => ['kind', 'modelId', 'apiKey', 'from'],
        };

        foreach (array_diff(array_map(strval(...), array_keys($data)), $known) as $key) {
            $errors["{$prefix}.{$key}"] = 'unknown';
        }

        if ($kind === MigrationStepKind::DeleteModel) {
            $from = $data['from'] ?? null;

            $apiKey = $data['apiKey'] ?? null;

            if (! is_string($apiKey)) {
                $errors["{$prefix}.apiKey"] = 'invalid';
            }

            if (! is_array($from) || ($from['id'] ?? null) !== $modelId) {
                $errors["{$prefix}.from"] = 'invalid';
            }

            if ($errors !== [] || ! is_array($from) || ! is_string($apiKey)) {
                throw new ValidationFailed($errors);
            }

            return new self($kind, $modelId, null, $apiKey, self::keyed($from), null, []);
        }

        $fieldId = $text('fieldId', Ids::FIELD_PATTERN);

        if ($fieldId === '') {
            $errors["{$prefix}.fieldId"] = 'invalid';
        }

        foreach (['from', 'to'] as $key) {
            if (! self::isField($data[$key] ?? null, $fieldId)) {
                $errors["{$prefix}.{$key}"] = 'invalid';
            }
        }

        $options = $kind === MigrationStepKind::ConvertField
            ? self::conversionOptions($data, $prefix, $errors)
            : self::translationOptions($data, $prefix, $errors);
        $from = $data['from'] ?? null;
        $to = $data['to'] ?? null;

        if ($errors === [] && is_array($from) && is_array($to)) {
            $errors = self::disagreements($kind, $from, $to, $options, $prefix);
        }

        if ($errors !== [] || ! is_array($from) || ! is_array($to)) {
            throw new ValidationFailed($errors);
        }

        return new self($kind, $modelId, $fieldId, null, self::keyed($from), self::keyed($to), $options);
    }

    /**
     * Where a field step's definitions disagree with what it says it does
     * (`mismatch`): a conversion's `to` must have its target `type` and keep
     * the translation; a translation step's `to` must have its `localized`,
     * and `from` the other one, keeping the type.
     *
     * @param  array<mixed>  $from
     * @param  array<mixed>  $to
     * @param  array<string, mixed>  $options
     * @return array<string, string>
     */
    private static function disagreements(MigrationStepKind $kind, array $from, array $to, array $options, string $prefix): array
    {
        $errors = [];

        if ($kind === MigrationStepKind::ConvertField) {
            if ($to['type'] !== $options['type']) {
                $errors["{$prefix}.to.type"] = 'mismatch';
            }

            if ($to['localized'] !== $from['localized']) {
                $errors["{$prefix}.to.localized"] = 'mismatch';
            }

            return $errors;
        }

        if ($to['localized'] !== $options['localized'] || $from['localized'] === $to['localized']) {
            $errors["{$prefix}.to.localized"] = 'mismatch';
        }

        if ($to['type'] !== $from['type']) {
            $errors["{$prefix}.to.type"] = 'mismatch';
        }

        return $errors;
    }

    /**
     * The definition before the step, as plain data: the field, or the
     * model for `deleteModel`.
     *
     * @return array<string, mixed>
     */
    public function from(): array
    {
        return self::plain($this->from);
    }

    /**
     * The field's definition after the step, as plain data; null for `deleteModel`.
     *
     * @return array<string, mixed>|null
     */
    public function to(): ?array
    {
        return $this->to === null ? null : self::plain($this->to);
    }

    /**
     * The conversion's target type (`convertField`).
     */
    public function type(): string
    {
        return is_string($this->options['type'] ?? null) ? $this->options['type'] : '';
    }

    /**
     * The conversion's target settings (`convertField`).
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $settings = $this->options['settings'] ?? null;

        return is_object($settings) || is_array($settings) ? self::plain($settings) : [];
    }

    public function localized(): bool
    {
        return ($this->options['localized'] ?? false) === true;
    }

    public function fromLocale(): ?string
    {
        return is_string($this->options['fromLocale'] ?? null) ? $this->options['fromLocale'] : null;
    }

    public function copyToAll(): bool
    {
        return ($this->options['copyToAll'] ?? false) === true;
    }

    /**
     * The step as its file has it, keys in a fixed order.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return match ($this->kind) {
            MigrationStepKind::DeleteModel => ['kind' => $this->kind->value, 'modelId' => $this->modelId, 'apiKey' => $this->apiKey, 'from' => self::json($this->from)],
            default => ['kind' => $this->kind->value, 'modelId' => $this->modelId, 'fieldId' => $this->fieldId, 'from' => self::json($this->from), 'to' => $this->to === null ? null : self::json($this->to), ...$this->options],
        };
    }

    /**
     * A definition as the schema files write it: settings and validations
     * are objects even when empty, also in a field kept as data. A model
     * read back as data keeps what it read.
     *
     * @param  Field|Model|array<string, mixed>  $definition
     * @return Field|Model|array<string, mixed>
     */
    private static function json(Field|Model|array $definition): Field|Model|array
    {
        if (! is_array($definition) || ! array_key_exists('type', $definition)) {
            return $definition;
        }

        foreach (['settings', 'validations'] as $key) {
            if (is_array($definition[$key] ?? null)) {
                $definition[$key] = (object) $definition[$key];
            }
        }

        return $definition;
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private static function conversionOptions(array $data, string $prefix, array &$errors): array
    {
        $settings = $data['settings'] ?? null;

        if (! is_string($data['type'] ?? null) || $data['type'] === '') {
            $errors["{$prefix}.type"] = 'invalid';
        }

        if (! is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            $errors["{$prefix}.settings"] = 'invalid';
        }

        return ['type' => is_string($data['type'] ?? null) ? $data['type'] : '', 'settings' => (object) (is_array($settings) ? $settings : [])];
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private static function translationOptions(array $data, string $prefix, array &$errors): array
    {
        $fromLocale = $data['fromLocale'] ?? null;

        if (! is_bool($data['localized'] ?? null)) {
            $errors["{$prefix}.localized"] = 'invalid';
        }

        if ($fromLocale !== null && (! is_string($fromLocale) || preg_match(Locales::PATTERN, $fromLocale) !== 1)) {
            $errors["{$prefix}.fromLocale"] = 'invalid';
        }

        if (! is_bool($data['copyToAll'] ?? null)) {
            $errors["{$prefix}.copyToAll"] = 'invalid';
        }

        return ['localized' => $data['localized'] ?? false, 'fromLocale' => is_string($fromLocale) ? $fromLocale : null, 'copyToAll' => $data['copyToAll'] ?? false];
    }

    /**
     * Whether `$value` reads as field `$id`'s definition: what a step
     * compares (its type, translation, and settings) is there.
     */
    private static function isField(mixed $value, string $id): bool
    {
        return is_array($value)
            && ($value['id'] ?? null) === $id
            && is_string($value['type'] ?? null)
            && is_bool($value['localized'] ?? null)
            && is_array($value['settings'] ?? []);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    private static function keyed(array $data): array
    {
        return array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param  object|array<mixed>  $value
     * @return array<string, mixed>
     */
    private static function plain(object|array $value): array
    {
        $decoded = json_decode(CanonicalJson::encode($value), true, 64, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? self::keyed($decoded) : [];
    }
}
