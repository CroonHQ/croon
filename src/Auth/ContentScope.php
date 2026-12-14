<?php

declare(strict_types=1);

namespace Croon\Auth;

use Croon\Schema\Schema;

/**
 * Which content a role reaches: every model or some, each with the actions
 * allowed on its records, and the languages whose values it may edit
 * (values of other languages stay readable). A role edits values shared by
 * every language (fields that are not translated) only when it may edit
 * every language, so a translator never changes what other languages show.
 * Forms are reached apart, with the forms permission (`Permission::ManageForms`):
 * every form or some, each read and maybe deleted, as their submissions
 * are never written. Built-in roles reach everything.
 */
final readonly class ContentScope
{
    /**
     * @param  array<string, non-empty-list<ContentAction>>|null  $models  actions by model ID, in `ContentAction` order with `read` first; null for every model with every action
     * @param  list<string>|null  $locales  language codes whose values it may edit; null for every language
     * @param  array<string, non-empty-list<ContentAction>>|null  $forms  actions by form ID (`read`, and maybe `delete`); null for every form with both
     */
    private function __construct(
        public ?array $models,
        public ?array $locales,
        public ?array $forms,
    ) {}

    public static function everything(): self
    {
        return new self(null, null, null);
    }

    /**
     * A scope with its actions in order and reading added wherever another
     * action is allowed; models and forms left without actions are dropped,
     * and a form keeps only reading and deleting. Without `$forms`, it
     * reaches no form.
     *
     * @param  array<string, list<ContentAction>>|null  $models
     * @param  list<string>|null  $locales
     * @param  array<string, list<ContentAction>>|null  $forms
     */
    public static function of(?array $models, ?array $locales, ?array $forms = []): self
    {
        return new self(
            self::normalized($models),
            $locales === null ? null : array_values(array_unique($locales)),
            self::normalized($forms, [ContentAction::Read, ContentAction::Delete]),
        );
    }

    /**
     * A scope as stored by `toArray()`. Whatever does not read as one
     * reaches nothing, never everything: only an explicit `null` under
     * `models`, `locales`, or `forms` means every model, language, or form,
     * and a missing key, or a value that is not a list, means none.
     */
    public static function fromArray(mixed $value): self
    {
        if (! is_array($value) || ! array_key_exists('models', $value) || ! array_key_exists('locales', $value)) {
            return new self([], [], []);
        }

        $locales = $value['locales'];

        return self::of(
            self::entriesFrom($value['models'], 'modelId'),
            $locales === null ? null : array_values(array_filter(is_array($locales) ? $locales : [], is_string(...))),
            array_key_exists('forms', $value) ? self::entriesFrom($value['forms'], 'formId') : [],
        );
    }

    /**
     * Whether it reaches every model with every action, and every language;
     * forms aside.
     */
    public function reachesAllContent(): bool
    {
        return $this->models === null && $this->locales === null;
    }

    /**
     * Whether it reaches every form with every action.
     */
    public function reachesAllForms(): bool
    {
        return $this->forms === null;
    }

    public function allows(string $modelId, ContentAction $action): bool
    {
        return $this->models === null || in_array($action, $this->models[$modelId] ?? [], true);
    }

    public function reads(string $modelId): bool
    {
        return $this->allows($modelId, ContentAction::Read);
    }

    /**
     * Whether `$action` (reading or deleting) may be taken on the
     * submissions of the form with ID `$formId`.
     */
    public function allowsForm(string $formId, ContentAction $action): bool
    {
        return $this->forms === null || in_array($action, $this->forms[$formId] ?? [], true);
    }

    public function readsForm(string $formId): bool
    {
        return $this->allowsForm($formId, ContentAction::Read);
    }

    /**
     * Whether values in `$locale` may change; null asks about values shared
     * by every language, which need every language.
     */
    public function editsLocale(?string $locale): bool
    {
        return $this->locales === null || ($locale !== null && in_array($locale, $this->locales, true));
    }

    /**
     * Whether this scope reaches all the content `$other` does: every model
     * with every action, and every language.
     */
    public function includesContent(self $other): bool
    {
        if ($this->locales !== null && ($other->locales === null || array_diff($other->locales, $this->locales) !== [])) {
            return false;
        }

        return self::covers($this->models, $other->models);
    }

    /**
     * Whether this scope reaches every form `$other` does, with every action.
     */
    public function includesForms(self $other): bool
    {
        return self::covers($this->forms, $other->forms);
    }

    /**
     * What both scopes reach, such as an API token limited by the current
     * role of the person who created it.
     */
    public function intersect(self $other): self
    {
        $locales = $this->locales ?? $other->locales;

        if ($this->locales !== null && $other->locales !== null) {
            $locales = array_values(array_intersect($this->locales, $other->locales));
        }

        return self::of(self::common($this->models, $other->models), $locales, self::common($this->forms, $other->forms));
    }

    /**
     * The scope without the models, forms, and languages `$schema` no
     * longer has, as it is shown: removing a model or a language from the
     * project removes it from every role. A model listed among the models
     * that is now a form, or the other way round, goes too.
     */
    public function within(Schema $schema): self
    {
        $models = $this->models === null
            ? null
            : array_filter($this->models, static fn(string $modelId): bool => $schema->model($modelId)?->kind->holdsSubmissions() === false, ARRAY_FILTER_USE_KEY);
        $forms = $this->forms === null
            ? null
            : array_filter($this->forms, static fn(string $formId): bool => $schema->model($formId)?->kind->holdsSubmissions() === true, ARRAY_FILTER_USE_KEY);
        $locales = $this->locales === null ? null : array_values(array_intersect($this->locales, $schema->localeCodes()));

        return new self($models, $locales, $forms);
    }

    /**
     * @return array{models: list<array{modelId: string, actions: list<string>}>|null, locales: list<string>|null, forms: list<array{formId: string, actions: list<string>}>|null}
     */
    public function toArray(): array
    {
        $models = $this->models === null ? null : array_map(
            static fn(string $modelId, array $actions): array => ['modelId' => $modelId, 'actions' => self::names($actions)],
            array_keys($this->models),
            $this->models,
        );
        $forms = $this->forms === null ? null : array_map(
            static fn(string $formId, array $actions): array => ['formId' => $formId, 'actions' => self::names($actions)],
            array_keys($this->forms),
            $this->forms,
        );

        return ['models' => $models, 'locales' => $this->locales, 'forms' => $forms];
    }

    /**
     * Actions by ID with reading added and in order, keeping only
     * `$allowed` when given; IDs left without actions are dropped.
     *
     * @param  array<string, list<ContentAction>>|null  $byId
     * @param  list<ContentAction>|null  $allowed
     * @return array<string, non-empty-list<ContentAction>>|null
     */
    private static function normalized(?array $byId, ?array $allowed = null): ?array
    {
        if ($byId === null) {
            return null;
        }

        $normalized = [];

        foreach ($byId as $id => $actions) {
            $kept = $allowed === null ? $actions : array_values(array_filter($actions, static fn(ContentAction $action): bool => in_array($action, $allowed, true)));

            if ($kept !== []) {
                $normalized[$id] = self::withReading($kept);
            }
        }

        return $normalized;
    }

    /**
     * Stored entries (`[{<key>: ID, actions: [...]}]`) as actions by ID;
     * null stays null (every one), anything else that is no list is none.
     *
     * @return array<string, list<ContentAction>>|null
     */
    private static function entriesFrom(mixed $stored, string $key): ?array
    {
        if ($stored === null) {
            return null;
        }

        $byId = [];

        foreach (is_array($stored) ? $stored : [] as $entry) {
            $id = is_array($entry) ? $entry[$key] ?? null : null;
            $actions = is_array($entry) && is_array($entry['actions'] ?? null) ? $entry['actions'] : [];

            if (is_string($id)) {
                $byId[$id] = array_values(array_filter(array_map(
                    static fn(mixed $action): ?ContentAction => is_string($action) ? ContentAction::tryFrom($action) : null,
                    $actions,
                )));
            }
        }

        return $byId;
    }

    /**
     * @param  list<ContentAction>  $actions
     * @return list<string>
     */
    private static function names(array $actions): array
    {
        return array_map(static fn(ContentAction $action): string => $action->value, $actions);
    }

    /**
     * Whether `$mine` reaches every action of `$theirs` (null for every one).
     *
     * @param  array<string, non-empty-list<ContentAction>>|null  $mine
     * @param  array<string, non-empty-list<ContentAction>>|null  $theirs
     */
    private static function covers(?array $mine, ?array $theirs): bool
    {
        if ($mine === null) {
            return true;
        }

        if ($theirs === null) {
            return false;
        }

        foreach ($theirs as $id => $actions) {
            if (array_udiff($actions, $mine[$id] ?? [], self::compare(...)) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * The actions both allow, by ID (null for every one).
     *
     * @param  array<string, non-empty-list<ContentAction>>|null  $a
     * @param  array<string, non-empty-list<ContentAction>>|null  $b
     * @return array<string, list<ContentAction>>|null
     */
    private static function common(?array $a, ?array $b): ?array
    {
        if ($a === null || $b === null) {
            return $a ?? $b;
        }

        $common = [];

        foreach ($a as $id => $actions) {
            $common[$id] = array_values(array_uintersect($actions, $b[$id] ?? [], self::compare(...)));
        }

        return $common;
    }

    /**
     * Reading, then the other actions of `$actions` in `ContentAction` order.
     *
     * @param  list<ContentAction>  $actions
     * @return non-empty-list<ContentAction>
     */
    private static function withReading(array $actions): array
    {
        return [ContentAction::Read, ...array_values(array_filter(
            ContentAction::cases(),
            static fn(ContentAction $action): bool => $action !== ContentAction::Read && in_array($action, $actions, true),
        ))];
    }

    private static function compare(ContentAction $a, ContentAction $b): int
    {
        return strcmp($a->value, $b->value);
    }
}
