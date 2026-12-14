<?php

declare(strict_types=1);

namespace Croon\Schema;

use JsonSerializable;

/**
 * One difference between the applied schema and the files, described well
 * enough to show without either schema: the model, field, or language it
 * concerns (as the files have it, or as it was applied when it is gone),
 * and its details, each a property that changed, with the old and new
 * values for those that explain it alone (an API name, a type, whether a
 * field is translated). `touchesData` says whether applying it touches
 * stored content; it is read from the structure only, never from what is
 * stored. `needsMigration` says that applying it needs an explicit
 * migration, which decides what happens to the stored values (a type or
 * translation change, a model's kind, a model removed with its records);
 * such changes are applied only once a migration covers them
 * (`migration`, the ID of a pending migration whose steps make it; see
 * `MigrationPlan::cover()` and `SchemaApplyJob`).
 *
 * The model, field, and language carry what a reader needs to describe
 * the change in words: whether sites read the model, the field's settings
 * (which name its kind, such as Markdown text), whether a language is
 * public, and, for a model added, its fields.
 */
final readonly class PendingChange implements JsonSerializable
{
    /**
     * @param  list<array{property: string, from?: mixed, to?: mixed, fromSettings?: object, toSettings?: object}>  $details
     */
    public function __construct(
        public PendingChangeKind $kind,
        public bool $touchesData,
        public ?Model $model = null,
        public ?Field $field = null,
        public ?Locale $locale = null,
        public array $details = [],
        public bool $needsMigration = false,
        public ?string $migration = null,
    ) {}

    /**
     * The same change, needing a migration: what `PendingChanges` finds
     * from what is stored, such as a removed model's records.
     */
    public function needingMigration(): self
    {
        return new self($this->kind, $this->touchesData, $this->model, $this->field, $this->locale, $this->details, true);
    }

    /**
     * The same change, covered by migration `$id`, which decides what
     * happens to the stored values.
     */
    public function coveredBy(string $id): self
    {
        return new self($this->kind, $this->touchesData, $this->model, $this->field, $this->locale, $this->details, $this->needsMigration, $id);
    }

    /**
     * Whether it needs a migration that no pending one covers: it cannot
     * be applied.
     */
    public function blocksApply(): bool
    {
        return $this->needsMigration && $this->migration === null;
    }

    /**
     * @return array{kind: string, touchesData: bool, needsMigration: bool, covered: bool, migration: string|null, model: array<string, mixed>|null, field: array{id: string, apiKey: string, label: string, type: string, settings: object}|null, locale: array{code: string, name: string, status: string}|null, details: list<array{property: string, from?: mixed, to?: mixed, fromSettings?: object, toSettings?: object}>}
     */
    public function jsonSerialize(): array
    {
        $model = $this->model === null ? null : [
            'id' => $this->model->id,
            'apiKey' => $this->model->apiKey,
            'label' => $this->model->label,
            'kind' => $this->model->kind->value,
            'publicRead' => $this->model->publicRead,
        ];

        if ($this->model !== null && $this->kind === PendingChangeKind::ModelAdded) {
            $model['fields'] = array_map(self::field(...), $this->model->fields);
        }

        return [
            'kind' => $this->kind->value,
            'touchesData' => $this->touchesData,
            'needsMigration' => $this->needsMigration,
            'covered' => $this->migration !== null,
            'migration' => $this->migration,
            'model' => $model,
            'field' => $this->field === null ? null : self::field($this->field),
            'locale' => $this->locale === null ? null : ['code' => $this->locale->code, 'name' => $this->locale->name, 'status' => $this->locale->status->value],
            'details' => $this->details,
        ];
    }

    /**
     * @return array{id: string, apiKey: string, label: string, type: string, settings: object}
     */
    private static function field(Field $field): array
    {
        return ['id' => $field->id, 'apiKey' => $field->apiKey, 'label' => $field->label, 'type' => $field->type, 'settings' => (object) $field->settings];
    }
}
