<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\ListColumns;
use Croon\Schema\Schema;
use Croon\Validation\ValidationFailed;

/**
 * How one person likes the panel: its theme and language, how dates and
 * times are written (format, 24-hour clock, time zone), and their own
 * record list columns per model over the model's. They follow the person
 * to every device. A null `language` keeps the one the browser shows (the
 * browser's own, or the one chosen on the sign-in screen); a null
 * `clock24` follows the language's convention; a null `timeZone` is the
 * browser's. API tokens have no preferences.
 */
final readonly class Preferences
{
    /** The panel's interface languages; grows with `panel/src/locales/`. */
    public const array LANGUAGES = ['en', 'ca', 'es', 'fr', 'it', 'de', 'pt'];

    /**
     * @param  array<string, ListColumns>  $listColumns  by model ID
     */
    public function __construct(
        public Theme $theme = Theme::System,
        public ?string $language = null,
        public DateFormat $dateFormat = DateFormat::System,
        public ?bool $clock24 = null,
        public ?string $timeZone = null,
        public array $listColumns = [],
    ) {}

    /**
     * Reads stored preferences, keeping the default of anything a later
     * version no longer accepts, so stored data can never break the panel.
     */
    public static function fromStored(mixed $data): self
    {
        if (! is_array($data)) {
            return new self();
        }

        $preferences = new self();

        foreach ($data as $key => $value) {
            try {
                $preferences = PreferenceChanges::read([$key => $value])->applyTo($preferences);
            } catch (ValidationFailed) {
                // A value this version no longer accepts keeps its default.
            }
        }

        return $preferences;
    }

    /**
     * The preferences without columns of models or fields that no longer
     * exist, or of fields that can no longer be columns, so schema changes
     * never break them.
     */
    public function forSchema(Schema $schema, FieldTypes $types): self
    {
        $columns = [];

        foreach ($this->listColumns as $modelId => $chosen) {
            $model = $schema->model($modelId);

            if ($model === null) {
                continue;
            }

            $fields = array_values(array_filter(
                $chosen->fields,
                static function (string $id) use ($model, $types): bool {
                    $field = $model->field($id);

                    return $field !== null && ListColumns::fits($model, $types->find($field->type));
                },
            ));
            $columns[$modelId] = new ListColumns($fields, $chosen->languages, $chosen->status, $chosen->updated);
        }

        return new self($this->theme, $this->language, $this->dateFormat, $this->clock24, $this->timeZone, $columns);
    }

    /**
     * `listColumns` is an object even when empty, so its JSON is always
     * `{}`-shaped, keyed by model ID.
     *
     * @return array{theme: string, language: string|null, dateFormat: string, clock24: bool|null, timeZone: string|null, listColumns: object}
     */
    public function toArray(): array
    {
        return [
            'theme' => $this->theme->value,
            'language' => $this->language,
            'dateFormat' => $this->dateFormat->value,
            'clock24' => $this->clock24,
            'timeZone' => $this->timeZone,
            'listColumns' => (object) array_map(static fn(ListColumns $columns): array => $columns->toArray(), $this->listColumns),
        ];
    }
}
