<?php

declare(strict_types=1);

namespace Croon\Schema;

/**
 * Lists what differs between two schemas, the applied one and the files,
 * as pending changes. Models and fields are matched by their immutable
 * IDs, never by API name, so a renamed model or field is one change (its
 * `apiKey` from and to), not a removal and an addition. Whether a change
 * touches data is read from the structure alone: removing a model, a
 * field, or a language, changing a model's kind or a field's type, turning
 * translation on or off, and making a field required (new or existing)
 * do; the rest only describes content, even a new or stricter validation
 * the values stored may not meet (they are fixed on their next save). Each
 * property that changed is a change of its own, so the list counts them
 * and each says alone whether it touches data. A change of a model's kind,
 * a field's type, or its translation needs a migration; whether a removed
 * model does depends on its records, which only `PendingChanges` reads.
 *
 * A field's type change also carries its settings before and after
 * (`fromSettings`, `toSettings`): they tell variants of one type apart,
 * such as plain and Markdown long text.
 *
 * Changes come in a fixed order: the languages, then each model in the
 * files' order with its fields, then the models that are gone, then the
 * editorial menu and the model order.
 */
final class SchemaDiff
{
    /** Model properties whose changes show their old and new values. */
    private const array MODEL_VALUES = ['apiKey', 'kind', 'label', 'publicRead'];

    /** Field properties whose changes show their old and new values. */
    private const array FIELD_VALUES = ['apiKey', 'type', 'localized', 'required', 'label'];

    /**
     * @return list<PendingChange>
     */
    public static function compare(Schema $applied, Schema $current): array
    {
        return [
            ...self::locales($applied, $current),
            ...self::models($applied, $current),
            ...self::arrangement($applied, $current),
        ];
    }

    /**
     * @return list<PendingChange>
     */
    private static function locales(Schema $applied, Schema $current): array
    {
        $changes = [];

        if ($applied->primaryLocale() !== $current->primaryLocale()) {
            $changes[] = new PendingChange(PendingChangeKind::PrimaryLocaleChanged, false, locale: $current->locales[0], details: [
                ['property' => 'primary', 'from' => $applied->primaryLocale(), 'to' => $current->primaryLocale()],
            ]);
        }

        foreach ($current->locales as $locale) {
            $previous = $applied->locale($locale->code);

            if ($previous === null) {
                $changes[] = new PendingChange(PendingChangeKind::LocaleAdded, false, locale: $locale);

                continue;
            }

            $details = [];

            if ($previous->name !== $locale->name) {
                $details[] = ['property' => 'name', 'from' => $previous->name, 'to' => $locale->name];
            }

            if ($previous->status !== $locale->status) {
                $details[] = ['property' => 'status', 'from' => $previous->status->value, 'to' => $locale->status->value];
            }

            foreach ($details as $detail) {
                $changes[] = new PendingChange(PendingChangeKind::LocaleChanged, false, locale: $locale, details: [$detail]);
            }
        }

        foreach ($applied->locales as $locale) {
            if ($current->locale($locale->code) === null) {
                $changes[] = new PendingChange(PendingChangeKind::LocaleRemoved, true, locale: $locale);
            }
        }

        // The other languages both have, in each order: the primary ones have their own change.
        $others = array_diff(
            array_intersect($applied->localeCodes(), $current->localeCodes()),
            [$applied->primaryLocale(), $current->primaryLocale()],
        );
        $before = array_values(array_intersect($applied->localeCodes(), $others));
        $after = array_values(array_intersect($current->localeCodes(), $others));

        if ($before !== $after) {
            $changes[] = new PendingChange(PendingChangeKind::LocalesReordered, false, details: [
                ['property' => 'order', 'from' => $before, 'to' => $after],
            ]);
        }

        return $changes;
    }

    /**
     * @return list<PendingChange>
     */
    private static function models(Schema $applied, Schema $current): array
    {
        $changes = [];

        foreach ($current->orderedModels() as $model) {
            $previous = $applied->model($model->id);

            if ($previous === null) {
                $changes[] = new PendingChange(PendingChangeKind::ModelAdded, false, $model);

                continue;
            }

            foreach (self::modelDetails($previous, $model) as $detail) {
                $kind = $detail['property'] === 'kind';
                $changes[] = new PendingChange(PendingChangeKind::ModelChanged, $kind, $model, details: [$detail], needsMigration: $kind);
            }

            array_push($changes, ...self::fields($previous, $model));
        }

        foreach ($applied->orderedModels() as $model) {
            if ($current->model($model->id) === null) {
                $changes[] = new PendingChange(PendingChangeKind::ModelRemoved, true, $model);
            }
        }

        return $changes;
    }

    /**
     * The model's own properties that changed, then `fieldOrder` when the
     * fields both versions have are in another order.
     *
     * @return list<array{property: string, from?: mixed, to?: mixed}>
     */
    private static function modelDetails(Model $previous, Model $model): array
    {
        $before = array_diff_key($previous->toArray(), ['id' => true, 'fields' => true]);
        $after = array_diff_key($model->toArray(), ['id' => true, 'fields' => true]);
        $details = self::differences($before, $after, self::MODEL_VALUES);

        $ids = static fn(Model $model): array => array_map(static fn(Field $field): string => $field->id, $model->fields);
        $kept = array_intersect($ids($previous), $ids($model));

        if (array_values(array_intersect($ids($previous), $kept)) !== array_values(array_intersect($ids($model), $kept))) {
            $details[] = ['property' => 'fieldOrder'];
        }

        return $details;
    }

    /**
     * @return list<PendingChange>
     */
    private static function fields(Model $previous, Model $model): array
    {
        $changes = [];

        foreach ($model->fields as $field) {
            $old = $previous->field($field->id);

            if ($old === null) {
                $changes[] = new PendingChange(PendingChangeKind::FieldAdded, $field->required, $model, $field);

                continue;
            }

            $details = self::differences(
                array_diff_key($old->toArray(), ['id' => true]),
                array_diff_key($field->toArray(), ['id' => true]),
                self::FIELD_VALUES,
            );

            foreach ($details as $detail) {
                if ($detail['property'] === 'type') {
                    $detail += ['fromSettings' => (object) $old->settings, 'toSettings' => (object) $field->settings];
                }

                $migration = in_array($detail['property'], ['type', 'localized'], true);
                $touchesData = $migration || ($detail['property'] === 'required' && $field->required);
                $changes[] = new PendingChange(PendingChangeKind::FieldChanged, $touchesData, $model, $field, details: [$detail], needsMigration: $migration);
            }
        }

        foreach ($previous->fields as $field) {
            if ($model->field($field->id) === null) {
                $changes[] = new PendingChange(PendingChangeKind::FieldRemoved, true, $model, $field);
            }
        }

        return $changes;
    }

    /**
     * The editorial menu and the model order, compared over the models both
     * schemas have, so a model added or removed is not also a change of
     * them.
     *
     * @return list<PendingChange>
     */
    private static function arrangement(Schema $applied, Schema $current): array
    {
        $changes = [];
        $models = array_values(array_intersect($applied->contentModelIds(), $current->contentModelIds()));
        $blocks = array_values(array_intersect($applied->blockModelIds(), $current->blockModelIds()));

        if (CanonicalJson::encode($applied->navigation->within($models)) !== CanonicalJson::encode($current->navigation->within($models))) {
            $changes[] = new PendingChange(PendingChangeKind::NavigationChanged, false);
        }

        if (CanonicalJson::encode($applied->modelOrder->within($models, $blocks)) !== CanonicalJson::encode($current->modelOrder->within($models, $blocks))) {
            $changes[] = new PendingChange(PendingChangeKind::ModelOrderChanged, false);
        }

        return $changes;
    }

    /**
     * Properties whose values differ, in the order they come; those in
     * `$withValues` with their old and new values.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<string>  $withValues
     * @return list<array{property: string, from?: mixed, to?: mixed}>
     */
    private static function differences(array $before, array $after, array $withValues): array
    {
        $details = [];

        foreach (array_keys($before + $after) as $property) {
            $from = $before[$property] ?? null;
            $to = $after[$property] ?? null;

            if (CanonicalJson::encode($from) === CanonicalJson::encode($to)) {
                continue;
            }

            $details[] = in_array($property, $withValues, true)
                ? ['property' => $property, 'from' => $from, 'to' => $to]
                : ['property' => $property];
        }

        return $details;
    }
}
