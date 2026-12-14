<?php

declare(strict_types=1);

namespace Croon\Users;

use Croon\Schema\Ids;
use Croon\Schema\ListColumns;
use Croon\Validation\ValidationFailed;
use DateTimeZone;

/**
 * A partial update of a person's preferences, validated: only the keys
 * given change. `language`, `clock24`, and `timeZone` take null to follow
 * the browser again; `listColumns` maps model IDs to that model's
 * columns, or to null to go back to the model's own. Columns are checked
 * for their shape only: models and fields that do not exist are dropped
 * when the preferences are read, so a schema change never breaks them.
 */
final readonly class PreferenceChanges
{
    private const array KEYS = ['theme', 'language', 'dateFormat', 'clock24', 'timeZone', 'listColumns'];

    private const array COLUMN_KEYS = ['fields', 'languages', 'status', 'updated'];

    /** More columns than any list can show; keeps stored preferences small. */
    private const int MAX_FIELDS = 50;

    /**
     * @param  array<string, ListColumns|null>  $listColumns  by model ID; null removes them
     */
    private function __construct(
        private ?Theme $theme,
        private bool $setsLanguage,
        private ?string $language,
        private ?DateFormat $dateFormat,
        private bool $setsClock24,
        private ?bool $clock24,
        private bool $setsTimeZone,
        private ?string $timeZone,
        private array $listColumns,
    ) {}

    /**
     * @param  array<mixed>  $input
     *
     * @throws ValidationFailed keyed by path, such as `timeZone` or `listColumns.m_….fields.0`
     */
    public static function read(array $input): self
    {
        $errors = [];

        foreach (array_keys($input) as $key) {
            if (! in_array($key, self::KEYS, true)) {
                $errors[(string) $key] = 'unknown';
            }
        }

        $theme = self::enum($input, 'theme', Theme::class, $errors);
        $dateFormat = self::enum($input, 'dateFormat', DateFormat::class, $errors);
        $language = $input['language'] ?? null;

        if ($language !== null && (! is_string($language) || ! in_array($language, Preferences::LANGUAGES, true))) {
            $errors['language'] = 'invalid';
            $language = null;
        }

        $clock24 = $input['clock24'] ?? null;

        if ($clock24 !== null && ! is_bool($clock24)) {
            $errors['clock24'] = 'invalid';
            $clock24 = null;
        }

        $timeZone = $input['timeZone'] ?? null;

        if ($timeZone !== null && (! is_string($timeZone) || ! self::isTimeZone($timeZone))) {
            $errors['timeZone'] = 'invalid';
            $timeZone = null;
        }

        $listColumns = array_key_exists('listColumns', $input) ? self::listColumns($input['listColumns'], $errors) : [];

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self(
            $theme,
            array_key_exists('language', $input),
            $language,
            $dateFormat,
            array_key_exists('clock24', $input),
            $clock24,
            array_key_exists('timeZone', $input),
            $timeZone,
            $listColumns,
        );
    }

    public function applyTo(Preferences $preferences): Preferences
    {
        $columns = $preferences->listColumns;

        foreach ($this->listColumns as $modelId => $chosen) {
            if ($chosen === null) {
                unset($columns[$modelId]);
            } else {
                $columns[$modelId] = $chosen;
            }
        }

        return new Preferences(
            theme: $this->theme ?? $preferences->theme,
            language: $this->setsLanguage ? $this->language : $preferences->language,
            dateFormat: $this->dateFormat ?? $preferences->dateFormat,
            clock24: $this->setsClock24 ? $this->clock24 : $preferences->clock24,
            timeZone: $this->setsTimeZone ? $this->timeZone : $preferences->timeZone,
            listColumns: $columns,
        );
    }

    /**
     * Whether PHP and browsers both know the zone: every IANA name, legacy
     * ones included (some browsers still report them), except `Factory`,
     * a placeholder of the time zone database that browsers refuse.
     */
    private static function isTimeZone(string $name): bool
    {
        return $name !== 'Factory' && in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
    }

    /**
     * @template T of Theme|DateFormat
     *
     * @param  array<mixed>  $input
     * @param  class-string<T>  $enum
     * @param  array<string, string>  $errors
     * @return T|null
     */
    private static function enum(array $input, string $key, string $enum, array &$errors): Theme|DateFormat|null
    {
        if (! array_key_exists($key, $input)) {
            return null;
        }

        $value = $input[$key];
        $case = is_string($value) ? $enum::tryFrom($value) : null;

        if ($case === null) {
            $errors[$key] = 'invalid';
        }

        return $case;
    }

    /**
     * @param  array<string, string>  $errors
     * @return array<string, ListColumns|null>
     */
    private static function listColumns(mixed $data, array &$errors): array
    {
        if (! is_array($data) || ($data !== [] && array_is_list($data))) {
            $errors['listColumns'] = 'invalid';

            return [];
        }

        $columns = [];

        foreach ($data as $modelId => $chosen) {
            $path = "listColumns.{$modelId}";

            if (preg_match(Ids::MODEL_PATTERN, (string) $modelId) !== 1) {
                $errors[$path] = 'invalid';
            } elseif ($chosen === null) {
                $columns[(string) $modelId] = null;
            } elseif (! is_array($chosen) || ($chosen !== [] && array_is_list($chosen))) {
                $errors[$path] = 'invalid';
            } else {
                $columns[(string) $modelId] = self::columns($chosen, $path, $errors);
            }
        }

        return $columns;
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string, string>  $errors
     */
    private static function columns(array $data, string $path, array &$errors): ListColumns
    {
        foreach (array_keys($data) as $key) {
            if (! in_array($key, self::COLUMN_KEYS, true)) {
                $errors["{$path}.{$key}"] = 'unknown';
            }
        }

        $fields = $data['fields'] ?? [];

        if (! is_array($fields) || ! array_is_list($fields) || count($fields) > self::MAX_FIELDS) {
            $errors["{$path}.fields"] = 'invalid';
            $fields = [];
        }

        $ids = [];

        foreach ($fields as $index => $id) {
            if (! is_string($id) || preg_match(Ids::FIELD_PATTERN, $id) !== 1) {
                $errors["{$path}.fields.{$index}"] = 'invalid';
            } elseif (in_array($id, $ids, true)) {
                $errors["{$path}.fields.{$index}"] = 'duplicate';
            } else {
                $ids[] = $id;
            }
        }

        $flags = [];

        foreach (['languages', 'status', 'updated'] as $key) {
            $flags[$key] = $data[$key] ?? true;

            if (! is_bool($flags[$key])) {
                $errors["{$path}.{$key}"] = 'invalid';
            }
        }

        return new ListColumns($ids, $flags['languages'] === true, $flags['status'] === true, $flags['updated'] === true);
    }
}
