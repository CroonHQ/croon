<?php

declare(strict_types=1);

namespace Croon\Content;

use Closure;
use Croon\Schema\CanonicalJson;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\AssetRules;
use Croon\Schema\FieldTypes\ContainsBlocks;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Support\JsonObjects;
use Croon\Validation\ValidationFailed;

/**
 * Checks content values against a model (each field's type and validations)
 * and turns them into stored values, cleaned by their type (HTML sanitized,
 * for example; a value left empty by cleaning is no value).
 * Input is keyed by API name; stored values are keyed by field ID. A
 * translated field takes an object of values by language, and only the
 * languages sent change. `null`, an empty text, and an empty list all clear
 * a value, so "empty" means the same everywhere. Values inside blocks
 * follow the same rules (see `FieldValues`). A field whose type is missing
 * is locked: its stored values are kept, no input changes them
 * (`type_missing`), and nothing about it is required. A field the values
 * hide (see `HiddenFields`) is not required and its validations are not
 * checked; a translated one is worked out in each language.
 */
final readonly class RecordValues
{
    private FieldValues $fields;

    private HiddenFields $hidden;

    public function __construct(private FieldTypes $types)
    {
        $this->fields = new FieldValues($types);
        $this->hidden = new HiddenFields($types->conditions(), $types);
    }

    /**
     * Applies `$input` to the stored `$current` values and returns the new
     * stored values, in field order and without fields the model no longer
     * has. With `$complete` false, values that are only unfinished (see
     * `FieldValues::INCOMPLETE`) are accepted, as drafts of models that
     * save incomplete drafts may be. Which fields are hidden is worked out
     * on the values once `$input` is in, first stored with no validations
     * checked, so a controlling field sent in the same input counts.
     *
     * @param  array<mixed>  $input
     * @param  array<string, mixed>  $current
     * @param  non-empty-list<string>  $locales
     * @return array<string, mixed>
     *
     * @throws ValidationFailed keyed by API name, or `apiName.locale`, with the place inside blocks after it
     */
    public function apply(Model $model, Schema $schema, array $locales, array $input, array $current, bool $complete = true): array
    {
        $errors = [];
        $byApiKey = array_column($model->fields, null, 'apiKey');

        foreach (array_keys($input) as $key) {
            if (! isset($byApiKey[$key])) {
                $errors[(string) $key] = 'unknown';
            } elseif (! $this->types->provides($byApiKey[$key])) {
                $errors[(string) $key] = 'type_missing';
            }
        }

        $shown = static fn(): bool => true;

        if ($this->hidden->canHide($model)) {
            $unchecked = [];
            $shown = $this->shown($model, $this->merged($model, $schema, $locales, $input, $current, $unchecked, $complete, static fn(): bool => false), $locales);
        }

        $values = $this->merged($model, $schema, $locales, $input, $current, $errors, $complete, $shown);

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $values;
    }

    /**
     * The values that differ between two sets of stored values of a model:
     * each translated field with a language whose value changed, and each
     * shared field whose value changed (`locale` null), so a change can be
     * checked against the languages someone may edit. A changed value that
     * holds blocks also lists the fields inside them that changed, at any
     * depth, each with its block model and the language and `key` of the
     * record's field that holds it: a block added or removed changes every
     * value it holds.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{model: Model, field: Field, locale: string|null, key: string}>
     */
    public function changes(Model $model, Schema $schema, array $before, array $after): array
    {
        $changes = [];

        foreach ($model->fields as $field) {
            $old = $before[$field->id] ?? null;
            $new = $after[$field->id] ?? null;
            $pairs = $field->localized ? self::pairsByLocale($old, $new) : [[null, $old, $new]];

            foreach ($pairs as [$locale, $oldValue, $newValue]) {
                if (self::same($oldValue, $newValue)) {
                    continue;
                }

                $key = $locale === null ? $field->apiKey : "{$field->apiKey}.{$locale}";
                $changes[] = ['model' => $model, 'field' => $field, 'locale' => $locale, 'key' => $key];

                foreach ($this->changedInside($field, $oldValue, $newValue, $schema) as [$blockModel, $inner]) {
                    $changes[] = ['model' => $blockModel, 'field' => $inner, 'locale' => $locale, 'key' => $key];
                }
            }
        }

        return $changes;
    }

    /**
     * Required fields without a value, ready to report, also inside blocks
     * (`sections.0.title`), and a form's yes or no that must be yes but is
     * not (`accepted`). A translated field needs a value in each of
     * `$locales`, the public languages when publishing; hidden ones are
     * being prepared and may stay empty. Fields the values hide are not
     * required.
     *
     * @param  list<string>  $locales
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    public function missingRequired(Model $model, Schema $schema, array $locales, array $values): array
    {
        $missing = [];
        $shown = $this->shown($model, $values, $locales);

        foreach ($this->editable($model) as $field) {
            $value = $values[$field->id] ?? null;

            if (! $field->localized) {
                if (! $shown($field, null)) {
                    continue;
                }

                if ($value === null && $this->types->requires($field)) {
                    $missing[$field->apiKey] = 'required';
                } elseif ($value !== true && $field->hasValidation('accepted')) {
                    // A form's yes or no that must be yes starts at no, or is
                    // left out; forms are never translated.
                    $missing[$field->apiKey] = 'accepted';
                }

                $missing += $this->fields->missingInside($field, $value, $schema, $field->apiKey);

                continue;
            }

            foreach ($locales as $locale) {
                $missing += $shown($field, $locale) ? $this->missingIn($field, $schema, $locale, $values) : [];
            }
        }

        return $missing;
    }

    /**
     * Values that are not finished yet (see `FieldValues::incomplete()`),
     * also inside blocks: shared values, and translated ones in each of
     * `$locales`, the public languages when publishing; not those of
     * fields the values hide.
     *
     * @param  list<string>  $locales
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    public function incomplete(Model $model, Schema $schema, array $locales, array $values): array
    {
        $found = [];
        $shown = $this->shown($model, $values, $locales);

        foreach ($this->editable($model) as $field) {
            $value = $values[$field->id] ?? null;

            if (! $field->localized) {
                $found += $shown($field, null) ? $this->fields->incomplete($field, $value, $schema, $field->apiKey) : [];

                continue;
            }

            foreach ($locales as $locale) {
                $found += $shown($field, $locale) ? $this->fields->incomplete($field, self::byLocale($value)[$locale] ?? null, $schema, "{$field->apiKey}.{$locale}") : [];
            }
        }

        return $found;
    }

    /**
     * Whether a required translated field of the model (or a required
     * field inside the blocks of a translated one) has no value in
     * `$locale`; one the values hide there needs none.
     *
     * @param  array<string, mixed>  $values
     */
    public function missingInLocale(Model $model, Schema $schema, string $locale, array $values): bool
    {
        $shown = $this->shown($model, $values, [$locale]);

        foreach ($this->editable($model) as $field) {
            if ($field->localized && $shown($field, $locale) && $this->missingIn($field, $schema, $locale, $values) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Stored values for a new record: each field's starting value (its
     * default, or no for a yes or no without one), under `$locale`
     * for translated fields (the primary language, or the record's first
     * language when it is not written in the primary one).
     *
     * @return array<string, mixed>
     */
    public function defaults(Model $model, string $locale): array
    {
        $values = [];

        foreach ($this->editable($model) as $field) {
            $value = $this->types->startingValue($field);

            if ($value !== null) {
                $values[$field->id] = $field->localized ? [$locale => $value] : $value;
            }
        }

        return $values;
    }

    /**
     * Stored values with each translated value of `$from` copied into `$to`,
     * which replaces what `$to` held, in the order of `$locales`. Values are
     * already stored as their field keeps them, so they are not checked
     * again.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $locales  the record's languages, with `$to`
     * @return array<string, mixed>
     */
    public function copyLocale(Model $model, array $values, string $from, string $to, array $locales): array
    {
        foreach ($model->fields as $field) {
            if (! $field->localized) {
                continue;
            }

            $byLocale = self::byLocale($values[$field->id] ?? null);
            unset($byLocale[$to]);

            if (isset($byLocale[$from])) {
                $byLocale[$to] = $byLocale[$from];
                $byLocale = array_replace(array_intersect_key(array_flip($locales), $byLocale), $byLocale);
            }

            if ($byLocale === []) {
                unset($values[$field->id]);
            } else {
                $values[$field->id] = $byLocale;
            }
        }

        return $values;
    }

    /**
     * Only the translated values of `$locale`, still held by language, such
     * as the values just copied into a language.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function inLocale(Model $model, array $values, string $locale): array
    {
        $inLocale = [];

        foreach ($model->fields as $field) {
            $value = $field->localized ? self::byLocale($values[$field->id] ?? null)[$locale] ?? null : null;

            if ($value !== null) {
                $inLocale[$field->id] = [$locale => $value];
            }
        }

        return $inLocale;
    }

    /**
     * Stored values without the translated values of `$locale`.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function withoutLocale(Model $model, array $values, string $locale): array
    {
        foreach ($model->fields as $field) {
            if (! $field->localized || ! is_array($values[$field->id] ?? null)) {
                continue;
            }

            $byLocale = self::byLocale($values[$field->id]);
            unset($byLocale[$locale]);

            if ($byLocale === []) {
                unset($values[$field->id]);
            } else {
                $values[$field->id] = $byLocale;
            }
        }

        return $values;
    }

    /**
     * Record IDs that the fields in `$apiKeys` point at, through relations
     * and record links, theirs and those inside their blocks, each with
     * the models it may belong to, the field (of the model) that holds it,
     * and the error key of the value it is in (see `FieldValues`).
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $apiKeys
     * @return list<array{field: Field, key: string, models: list<string>, ids: list<string>}>
     */
    public function references(Model $model, Schema $schema, array $values, array $apiKeys): array
    {
        $references = [];

        foreach ($model->fields as $field) {
            if (in_array($field->apiKey, $apiKeys, true)) {
                foreach ($this->fields->recordReferences($field, $values[$field->id] ?? null, $schema) as $reference) {
                    $references[] = ['field' => $field, ...$reference];
                }
            }
        }

        return $references;
    }

    /**
     * Asset IDs that the fields in `$apiKeys` hold, theirs and those inside
     * their blocks, each with the rules of the media field that holds it,
     * the field (of the model) it is in, and the error key of its value.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $apiKeys
     * @return list<array{field: Field, key: string, rules: AssetRules, ids: list<string>}>
     */
    public function assets(Model $model, Schema $schema, array $values, array $apiKeys): array
    {
        $assets = [];

        foreach ($model->fields as $field) {
            if (in_array($field->apiKey, $apiKeys, true)) {
                foreach ($this->fields->assetReferences($field, $values[$field->id] ?? null, $schema) as $reference) {
                    $assets[] = ['field' => $field, ...$reference];
                }
            }
        }

        return $assets;
    }

    /**
     * `$input` applied to `$current`, each value checked as a shown or a
     * hidden field as `$shown` says.
     *
     * @param  array<mixed>  $input
     * @param  array<string, mixed>  $current
     * @param  non-empty-list<string>  $locales
     * @param  array<string, string>  $errors
     * @param  Closure(Field, string|null): bool  $shown
     * @return array<string, mixed>
     */
    private function merged(Model $model, Schema $schema, array $locales, array $input, array $current, array &$errors, bool $complete, Closure $shown): array
    {
        $values = [];

        foreach ($model->fields as $field) {
            $value = $current[$field->id] ?? null;

            if (array_key_exists($field->apiKey, $input) && $this->types->provides($field)) {
                $value = $field->localized
                    ? $this->localized($field, $schema, $locales, $input[$field->apiKey], self::byLocale($value), $errors, $complete, $shown)
                    : $this->fields->store($field, $input[$field->apiKey], $schema, $field->apiKey, $errors, $complete, $shown($field, null));
            }

            if ($value !== null && $value !== []) {
                $values[$field->id] = $value;
            }
        }

        return $values;
    }

    /**
     * Whether stored `$values` show a field: a shared one (`null`), or a
     * translated one in a language of `$locales`.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $locales
     * @return Closure(Field, string|null): bool
     */
    private function shown(Model $model, array $values, array $locales): Closure
    {
        if (! $this->hidden->canHide($model)) {
            return static fn(): bool => true;
        }

        $hidden = ['' => $this->hidden->of($model, $values, null)];

        foreach ($locales as $locale) {
            $hidden[$locale] = $this->hidden->of($model, $values, $locale);
        }

        return static fn(Field $field, ?string $locale): bool => ! in_array($field->id, $hidden[$locale ?? ''] ?? [], true);
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  non-empty-list<string>  $locales
     * @param  array<string, string>  $errors
     * @param  Closure(Field, string|null): bool  $shown
     * @return array<string, mixed>
     */
    private function localized(Field $field, Schema $schema, array $locales, mixed $input, array $current, array &$errors, bool $complete, Closure $shown): array
    {
        $input = JsonObjects::members($input);

        if ($input === null) {
            return [];
        }

        // `{}` decodes to an empty array: no language sent, nothing changes.
        if ($input === []) {
            return $current;
        }

        if (! is_array($input) || array_is_list($input)) {
            $errors[$field->apiKey] = 'invalid';

            return $current;
        }

        foreach ($input as $locale => $value) {
            $locale = (string) $locale;

            if (! in_array($locale, $locales, true)) {
                $errors["{$field->apiKey}.{$locale}"] = 'unknown_locale';
                continue;
            }

            $current[$locale] = $this->fields->store($field, $value, $schema, "{$field->apiKey}.{$locale}", $errors, $complete, $shown($field, $locale));
        }

        $ordered = [];

        foreach ($locales as $locale) {
            if (isset($current[$locale])) {
                $ordered[$locale] = $current[$locale];
            }
        }

        return $ordered;
    }

    /**
     * The fields of `$model` whose type this installation provides: the
     * others are locked, and their values are neither required nor
     * given defaults.
     *
     * @return list<Field>
     */
    private function editable(Model $model): array
    {
        return array_values(array_filter($model->fields, $this->types->provides(...)));
    }

    /**
     * What a translated field lacks in `$locale`: its own value when it is
     * required, or required values inside its blocks.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    private function missingIn(Field $field, Schema $schema, string $locale, array $values): array
    {
        $key = "{$field->apiKey}.{$locale}";
        $value = self::byLocale($values[$field->id] ?? null)[$locale] ?? null;

        if ($value === null) {
            return $this->types->requires($field) ? [$key => 'required'] : [];
        }

        return $this->fields->missingInside($field, $value, $schema, $key);
    }

    /**
     * The fields inside the blocks of `$field` whose values differ between
     * `$old` and `$new`, at any depth, with the block model each belongs
     * to. Blocks are matched by ID; a block only on one side, or whose
     * block model changed, changes each value it holds.
     *
     * @return list<array{0: Model, 1: Field}>
     */
    private function changedInside(Field $field, mixed $old, mixed $new, Schema $schema): array
    {
        $type = $this->types->find($field->type);

        if (! $type instanceof ContainsBlocks) {
            return [];
        }

        $blocks = [];

        foreach (['before' => $old, 'after' => $new] as $side => $value) {
            foreach ($value === null ? [] : $type->blocks($value, $field->settings) as $block) {
                $blocks[$block['id']][$side] = $block;
            }
        }

        $changed = [];

        foreach ($blocks as $pair) {
            $before = $pair['before'] ?? null;
            $after = $pair['after'] ?? null;
            $sides = $before !== null && $after !== null && $before['type'] !== $after['type'] ? [[$before, null], [null, $after]] : [[$before, $after]];

            foreach ($sides as [$blockBefore, $blockAfter]) {
                array_push($changed, ...$this->changedInBlock($blockBefore, $blockAfter, $schema));
            }
        }

        return $changed;
    }

    /**
     * @param  array{id: string, type: string, values: array<mixed>}|null  $before
     * @param  array{id: string, type: string, values: array<mixed>}|null  $after
     * @return list<array{0: Model, 1: Field}>
     */
    private function changedInBlock(?array $before, ?array $after, Schema $schema): array
    {
        $blockModel = $schema->model(($before ?? $after)['type'] ?? '');
        $changed = [];

        if ($blockModel === null) {
            return [];
        }

        foreach ($blockModel->fields as $inner) {
            $old = $before['values'][$inner->id] ?? null;
            $new = $after['values'][$inner->id] ?? null;

            if (! self::same($old, $new)) {
                $changed[] = [$blockModel, $inner];
                array_push($changed, ...$this->changedInside($inner, $old, $new, $schema));
            }
        }

        return $changed;
    }

    /**
     * The values of a translated field before and after, per language
     * either side has.
     *
     * @return list<array{0: string, 1: mixed, 2: mixed}>
     */
    private static function pairsByLocale(mixed $old, mixed $new): array
    {
        $old = self::byLocale($old);
        $new = self::byLocale($new);
        $pairs = [];

        foreach (array_keys($old + $new) as $locale) {
            $pairs[] = [(string) $locale, $old[$locale] ?? null, $new[$locale] ?? null];
        }

        return $pairs;
    }

    /**
     * Whether two stored values are the same, whatever the order of the
     * keys of their objects (a JSON value sent back by a browser may list
     * them in another order).
     */
    private static function same(mixed $a, mixed $b): bool
    {
        return CanonicalJson::encode(self::sortedKeys($a)) === CanonicalJson::encode(self::sortedKeys($b));
    }

    private static function sortedKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::sortedKeys(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * Stored values of a translated field, by language.
     *
     * @return array<string, mixed>
     */
    private static function byLocale(mixed $value): array
    {
        return is_array($value) ? array_filter($value, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }
}
