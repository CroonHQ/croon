<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Schema\FieldTypes\ContainsBlocks;
use Croon\Schema\FieldTypes\DescribesPage;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\FitsForms;
use Croon\Schema\FieldTypes\OnlyInForms;
use Croon\Validation\ValidationFailed;

/**
 * The structure of an installation: its languages, every model, their
 * fields, the editorial menu, and the order models are listed in. Immutable: each change returns a new
 * schema, checked before it is saved. The menu always matches the models:
 * entries of models the schema does not have (a deleted model, or one
 * removed from the files by hand) are dropped, and models it neither places
 * nor hides (a new model, or a menu from an older file) are added at its
 * end, after the media library when the menu does not place that either.
 * That completion is derived: the files and the hash keep the menu as it
 * was given, and each change carries the completed menu forward, so the
 * next change writes it. The model order is completed the same way (see
 * `ModelOrder`): models a list leaves out follow at its end. Forms are
 * in neither: they are no content, so the menu never places them, and
 * they are listed in API name order.
 */
final readonly class Schema
{
    /**
     * How deep blocks may nest: a block field of a record holds blocks
     * (one level), whose own block fields hold blocks (two), and so on.
     * Bounded so that records, and what sites read, stay small.
     */
    public const int MAXIMUM_BLOCK_DEPTH = 3;

    /** Field names a block's values may not take: the Content API uses them for each block. */
    public const array RESERVED_BLOCK_FIELD_NAMES = ['type'];

    /** @var array<string, Model> models by ID, sorted by API name */
    private array $models;

    /** The editorial menu, completed: every model and the media library is placed or hidden. */
    public Navigation $navigation;

    /**
     * The menu as it was given, which the files keep and the hash covers:
     * read from `project.json`, or completed already when a change made it.
     */
    private Navigation $givenNavigation;

    /** The order of models and of blocks, completed: every model is in its list. */
    public ModelOrder $modelOrder;

    /** The model order as it was given, which the files keep and the hash covers. */
    private ModelOrder $givenModelOrder;

    /**
     * @param  list<Model>  $models
     * @param  non-empty-list<Locale>  $locales  content languages, the primary one first
     */
    public function __construct(
        array $models = [],
        public array $locales = [new Locale('en', 'English')],
        Navigation $navigation = new Navigation(),
        ModelOrder $modelOrder = new ModelOrder(),
    ) {
        usort($models, static fn(Model $a, Model $b): int => strcmp($a->apiKey, $b->apiKey));
        $this->models = array_column($models, null, 'id');
        $this->givenNavigation = $navigation->within($this->contentModelIds());
        $this->navigation = $this->givenNavigation->completedWith($this->contentModelIds());
        $this->givenModelOrder = $modelOrder->within($this->contentModelIds(), $this->blockModelIds());
        $this->modelOrder = $this->givenModelOrder->completedWith($this->contentModelIds(), $this->blockModelIds());
    }

    /**
     * The language of content that is not translated, and the last fallback
     * of translated content.
     */
    public function primaryLocale(): string
    {
        return $this->locales[0]->code;
    }

    /**
     * Codes of every content language, the primary one first.
     *
     * @return non-empty-list<string>
     */
    public function localeCodes(): array
    {
        return array_map(static fn(Locale $locale): string => $locale->code, $this->locales);
    }

    /**
     * The languages sites can read, the primary one first.
     *
     * @return list<Locale>
     */
    public function publicLocales(): array
    {
        return array_values(array_filter($this->locales, static fn(Locale $locale): bool => $locale->isPublic()));
    }

    /**
     * Codes of the languages sites can read, the primary one first.
     *
     * @return list<string>
     */
    public function publicLocaleCodes(): array
    {
        return array_map(static fn(Locale $locale): string => $locale->code, $this->publicLocales());
    }

    public function locale(string $code): ?Locale
    {
        foreach ($this->locales as $locale) {
            if ($locale->code === $code) {
                return $locale;
            }
        }

        return null;
    }

    /**
     * @param  non-empty-list<Locale>  $locales
     */
    public function withLocales(array $locales): self
    {
        return $this->changed($this->models(), $locales);
    }

    /**
     * The menu as given: `project.json`'s when reading the files, or a
     * whole new one. Other changes carry the completed menu forward.
     */
    public function withNavigation(Navigation $navigation): self
    {
        return new self($this->models(), $this->locales, $navigation, $this->givenModelOrder);
    }

    /**
     * The model order as given: `project.json`'s when reading the files, or
     * a whole new one (`models.reorder`).
     */
    public function withModelOrder(ModelOrder $order): self
    {
        return new self($this->models(), $this->locales, $this->givenNavigation, $order);
    }

    /**
     * IDs of the collections and singletons, which have records and can be
     * placed in the editorial menu, in API name order.
     *
     * @return list<string>
     */
    public function contentModelIds(): array
    {
        $ids = [];

        foreach ($this->models as $model) {
            if ($model->kind->holdsContent()) {
                $ids[] = $model->id;
            }
        }

        return $ids;
    }

    /**
     * IDs of the forms, whose records are submissions, in API name order.
     *
     * @return list<string>
     */
    public function formModelIds(): array
    {
        $ids = [];

        foreach ($this->models as $model) {
            if ($model->kind->holdsSubmissions()) {
                $ids[] = $model->id;
            }
        }

        return $ids;
    }

    /**
     * IDs of the blocks, in API name order.
     *
     * @return list<string>
     */
    public function blockModelIds(): array
    {
        $ids = [];

        foreach ($this->models as $model) {
            if ($model->kind === ModelKind::Block) {
                $ids[] = $model->id;
            }
        }

        return $ids;
    }

    /**
     * Every model as the panel's Schema area lists them: the
     * collections and singletons in the model order, then the forms in API
     * name order, then the blocks in the model order.
     *
     * @return list<Model>
     */
    public function orderedModels(): array
    {
        return array_map(
            fn(string $id): Model => $this->models[$id],
            [...$this->modelOrder->models, ...$this->formModelIds(), ...$this->modelOrder->blocks],
        );
    }

    public function modelByApiKey(string $apiKey): ?Model
    {
        foreach ($this->models as $model) {
            if ($model->apiKey === $apiKey) {
                return $model;
            }
        }

        return null;
    }

    /**
     * @return list<Model>
     */
    public function models(): array
    {
        return array_values($this->models);
    }

    public function model(string $id): ?Model
    {
        return $this->models[$id] ?? null;
    }

    /**
     * API names must differ in more than letter case: they name files, and
     * file systems on macOS and Windows ignore case.
     *
     * @throws ValidationFailed when another model already has its API name
     */
    public function withModel(Model $model): self
    {
        foreach ($this->models as $other) {
            if ($other->id !== $model->id && strcasecmp($other->apiKey, $model->apiKey) === 0) {
                throw new ValidationFailed(['apiKey' => 'taken']);
            }
        }

        return $this->changed(array_values([...$this->models, $model->id => $model]), $this->locales);
    }

    public function withoutModel(string $id): self
    {
        return $this->changed(array_values(array_filter($this->models, static fn(Model $model): bool => $model->id !== $id)), $this->locales);
    }

    /**
     * A schema of `$models` and `$locales` with this one's menu completed
     * for those models, as it is then saved: a new model goes at the end of
     * the stored menu, not only of the sidebar's. So does the model order,
     * for the lists someone arranged; a list nobody arranged stays API name
     * order.
     *
     * @param  list<Model>  $models
     * @param  non-empty-list<Locale>  $locales
     */
    private function changed(array $models, array $locales): self
    {
        $completed = new self($models, $locales, $this->navigation, $this->storedModelOrder() ?? new ModelOrder());

        return new self($models, $locales, $completed->navigation, $completed->modelOrder);
    }

    /**
     * Fields of other models that refer to `$modelId`.
     *
     * @return list<array{model: Model, field: Field}>
     */
    public function referencesTo(string $modelId, FieldTypes $types): array
    {
        $found = [];

        foreach ($this->models as $model) {
            foreach ($model->fields as $field) {
                $referenced = $types->find($field->type)?->referencedModels($field->settings) ?? [];

                if ($model->id !== $modelId && in_array($modelId, $referenced, true)) {
                    $found[] = ['model' => $model, 'field' => $field];
                }
            }
        }

        return $found;
    }

    /**
     * IDs of the models with records (every kind but blocks) whose records
     * may hold blocks of block model `$blockId`, in one of their fields or
     * inside other blocks, in API name order: the records a change to the
     * block's stored values goes through.
     *
     * @return list<string>
     */
    public function modelsHolding(string $blockId, FieldTypes $types): array
    {
        return $this->holding($blockId, $types)[0];
    }

    /**
     * IDs of the other block models that hold blocks of block model
     * `$blockId`, directly or inside others, in API name order: those
     * between it and the models of `modelsHolding()`.
     *
     * @return list<string>
     */
    public function blocksHolding(string $blockId, FieldTypes $types): array
    {
        return $this->holding($blockId, $types)[1];
    }

    /**
     * @return array{0: list<string>, 1: list<string>} the models with records that hold the block, and the block models that do
     */
    private function holding(string $blockId, FieldTypes $types): array
    {
        $held = [$blockId => true];
        $holders = [];

        // Each pass adds the block models that hold one found so far, until a pass adds none.
        do {
            $found = count($held);

            foreach ($this->models as $model) {
                foreach ($model->fields as $field) {
                    $type = $types->find($field->type);
                    $holds = $type instanceof ContainsBlocks && array_intersect_key(array_flip($type->blockModels($field->settings)), $held) !== [];

                    if ($holds && $model->kind === ModelKind::Block) {
                        $held[$model->id] = true;
                    } elseif ($holds) {
                        $holders[$model->id] = true;
                    }
                }
            }
        } while (count($held) > $found);

        unset($held[$blockId]);

        return [array_keys($holders), array_keys($held)];
    }

    /**
     * Fields that refer to a model that does not exist or of a kind their
     * type cannot refer to (`settings`): the models a field holds blocks of
     * must be blocks, and the others may not be; none may be a form. Also fields that refer to
     * a field of their model that does not exist or has a type they cannot
     * refer to (`settings.<name>`).
     *
     * @return list<array{model: Model, index: int, key: string}>
     */
    public function brokenReferences(FieldTypes $types): array
    {
        $broken = [];

        foreach ($this->models as $model) {
            foreach ($model->fields as $index => $field) {
                $type = $types->find($field->type);

                if ($type === null) {
                    continue;
                }

                $blocks = $type instanceof ContainsBlocks ? $type->blockModels($field->settings) : [];

                foreach ($type->referencedModels($field->settings) as $target) {
                    $targetModel = $this->model($target);
                    // Nothing refers to a form: its submissions would reach what refers to them.
                    $fits = $targetModel !== null && ! $targetModel->kind->holdsSubmissions() && (in_array($target, $blocks, true)
                        ? $targetModel->kind === ModelKind::Block
                        : $type->canReference($targetModel->kind));

                    if (! $fits) {
                        $broken[] = ['model' => $model, 'index' => $index, 'key' => 'settings'];
                        break;
                    }
                }

                foreach ($type->referencedFields($field->settings) as $setting => $target) {
                    $targetField = $model->field($target);

                    // A field whose type is missing keeps the references it had.
                    if ($targetField === null || $targetField->id === $field->id || ($types->provides($targetField) && ! $type->canReferenceField($targetField->type))) {
                        $broken[] = ['model' => $model, 'index' => $index, 'key' => "settings.{$setting}"];
                    }
                }
            }
        }

        return $broken;
    }

    /**
     * Conditions of fields and layout groups that cannot hold, each with
     * its target, the target's JSON path in the model's file (`fields.3`,
     * `layout.0`), the key inside the target, and the code. The field a
     * condition names must be another field of the model, outside the
     * group it controls (`condition.field: invalid_reference`), and
     * following controllers must never lead back to what it controls
     * (`condition.field: cycle`). Conditions that pass are then checked by
     * the interpreter a package registers, if any (`condition.values.1:
     * not_allowed`); not those of a field, or naming one, whose type is
     * missing, which keep what they had.
     *
     * @return list<array{model: Model, target: Field|Section, path: string, key: string, code: string}>
     */
    public function conditionProblems(FieldTypes $types): array
    {
        $problems = [];

        foreach ($this->models as $model) {
            $targets = [];

            foreach ($model->fields as $index => $field) {
                $targets["fields.{$index}"] = $field;
            }

            foreach ($targets + $model->layout->groups() as $path => $target) {
                foreach (self::conditionErrors($model, $target, $types) as $key => $code) {
                    $problems[] = ['model' => $model, 'target' => $target, 'path' => $path, 'key' => $key, 'code' => $code];
                }
            }
        }

        return $problems;
    }

    /**
     * @return array<string, string> codes by key inside the target
     */
    private static function conditionErrors(Model $model, Field|Section $target, FieldTypes $types): array
    {
        $condition = $target->condition;

        if ($condition === null) {
            return [];
        }

        $controlled = $target instanceof Field ? [$target->id] : $target->fieldIds();
        $controller = $model->field($condition->field);

        if ($controller === null || in_array($controller->id, $controlled, true)) {
            return ['condition.field' => 'invalid_reference'];
        }

        if (self::controlledBy($model, $controller->id, $controlled)) {
            return ['condition.field' => 'cycle'];
        }

        $interpreter = $types->conditions();

        if ($interpreter === null || ! $types->provides($controller) || ($target instanceof Field && ! $types->provides($target))) {
            return [];
        }

        $errors = [];

        foreach ($interpreter->check($condition, $model, $target) as $key => $code) {
            $errors[$key === '' ? 'condition' : "condition.{$key}"] = $code;
        }

        return $errors;
    }

    /**
     * Generations of fields that cannot be, each with its field, the
     * field's JSON path in the model's file (`fields.3`), the key inside
     * the field, and the code. Only text, long text, and SEO fields of
     * collections and singletons are generated (`generation:
     * unsupported`), from other fields of the model
     * (`generation.fields.1: invalid_reference`), and an SEO field's texts
     * have limits of their own (`generation.limit: unsupported`).
     *
     * @return list<array{model: Model, target: Field, path: string, key: string, code: string}>
     */
    public function generationProblems(): array
    {
        $problems = [];

        foreach ($this->models as $model) {
            foreach ($model->fields as $index => $field) {
                foreach (self::generationErrors($model, $field) as $key => $code) {
                    $problems[] = ['model' => $model, 'target' => $field, 'path' => "fields.{$index}", 'key' => $key, 'code' => $code];
                }
            }
        }

        return $problems;
    }

    /**
     * @return array<string, string> codes by key inside the field
     */
    private static function generationErrors(Model $model, Field $field): array
    {
        $generation = $field->generation;

        if ($generation === null) {
            return [];
        }

        if (! in_array($field->type, Generation::TYPES, true) || ! in_array($model->kind, [ModelKind::Collection, ModelKind::Singleton], true)) {
            return ['generation' => 'unsupported'];
        }

        $errors = [];

        foreach ($generation->fields as $index => $id) {
            if ($id === $field->id || $model->field($id) === null) {
                $errors["generation.fields.{$index}"] = 'invalid_reference';
            }
        }

        if ($generation->limit !== null && $field->type === 'seo') {
            $errors['generation.limit'] = 'unsupported';
        }

        return $errors;
    }

    /**
     * Whether following the controllers of `$fieldId` (its own
     * condition's field and that of its group), and theirs, reaches one of
     * `$controlled`.
     *
     * @param  list<string>  $controlled
     */
    private static function controlledBy(Model $model, string $fieldId, array $controlled): bool
    {
        $pending = [$fieldId];
        $seen = [];

        while (($id = array_pop($pending)) !== null) {
            if (in_array($id, $controlled, true)) {
                return true;
            }

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $controllers = [$model->field($id)?->condition?->field, $model->layout->groupOf($id)?->condition?->field];
            $pending = [...$pending, ...array_filter($controllers, is_string(...))];
        }

        return false;
    }

    /**
     * Fields that break the rules of blocks or of forms, each with its key
     * and code (see `formProblems()` for forms). A field of a type made
     * for forms alone (`OnlyInForms`) in any other model is
     * `type: unsupported`, and only a form's yes or no may have to be yes
     * (`validations.accepted: unsupported` elsewhere). Values of blocks
     * live inside the record that holds them, so the fields of a block model are never translated on their own
     * (`localized: unsupported`: the block field that holds them is
     * translated or not) nor unique (`validations.unique: unsupported`),
     * and none is named `type` (`apiKey: reserved`) or describes a page
     * (`type: unsupported` for SEO fields, which describe the record's
     * page, not a section of it). Blocks nest at most
     * `MAXIMUM_BLOCK_DEPTH` levels, never inside themselves: a field of a
     * block model that would nest deeper is `settings: too_deep`.
     *
     * @return list<array{model: Model, index: int, key: string, code: string}>
     */
    public function kindProblems(FieldTypes $types): array
    {
        $problems = [];
        $depths = [];

        foreach ($this->models as $model) {
            if ($model->kind->holdsSubmissions()) {
                $problems = [...$problems, ...self::formProblems($model, $types)];

                continue;
            }

            if ($model->kind !== ModelKind::Block) {
                foreach ($model->fields as $index => $field) {
                    if ($types->find($field->type) instanceof OnlyInForms) {
                        $problems[] = ['model' => $model, 'index' => $index, 'key' => 'type', 'code' => 'unsupported'];
                    }

                    if ($field->hasValidation('accepted')) {
                        $problems[] = ['model' => $model, 'index' => $index, 'key' => 'validations.accepted', 'code' => 'unsupported'];
                    }
                }

                continue;
            }

            foreach ($model->fields as $index => $field) {
                $type = $types->find($field->type);
                $checks = [
                    'type' => $type instanceof DescribesPage || $type instanceof OnlyInForms,
                    'localized' => $field->localized,
                    'validations.unique' => $field->hasValidation('unique'),
                    'validations.accepted' => $field->hasValidation('accepted'),
                    'apiKey' => in_array($field->apiKey, self::RESERVED_BLOCK_FIELD_NAMES, true),
                    'settings' => $type instanceof ContainsBlocks
                        && $this->blockDepth($type->blockModels($field->settings), $types, $depths, [$model->id => true]) >= self::MAXIMUM_BLOCK_DEPTH,
                ];

                foreach (array_keys(array_filter($checks)) as $key) {
                    $problems[] = ['model' => $model, 'index' => $index, 'key' => $key, 'code' => match ($key) {
                        'apiKey' => 'reserved',
                        'settings' => 'too_deep',
                        default => 'unsupported',
                    }];
                }
            }
        }

        return $problems;
    }

    /**
     * Fields of a form that break its rules. What a visitor sends is the
     * same in every language, and a site translates its own labels, so no
     * field is translated (`localized: form_shared`), and none is unique
     * (`validations.unique: unsupported`): a clash would tell a visitor what
     * someone else sent. Only field types that
     * fit forms (`FitsForms`) are allowed: `type: unsupported` for others,
     * and `settings: unsupported` for settings that make a fitting type
     * unfit (a long text that is not plain). A field whose type no loaded
     * package provides is kept as it is.
     *
     * @return list<array{model: Model, index: int, key: string, code: string}>
     */
    private static function formProblems(Model $model, FieldTypes $types): array
    {
        $problems = [];

        foreach ($model->fields as $index => $field) {
            $type = $types->find($field->type);

            if ($field->localized) {
                $problems[] = ['model' => $model, 'index' => $index, 'key' => 'localized', 'code' => 'form_shared'];
            }

            // A clash would tell a visitor what someone else already sent.
            if ($field->hasValidation('unique')) {
                $problems[] = ['model' => $model, 'index' => $index, 'key' => 'validations.unique', 'code' => 'unsupported'];
            }

            if ($type !== null && ! $type instanceof FitsForms) {
                $problems[] = ['model' => $model, 'index' => $index, 'key' => 'type', 'code' => 'unsupported'];
            } elseif ($type instanceof FitsForms && ! $type->fitsForms($field->settings)) {
                $problems[] = ['model' => $model, 'index' => $index, 'key' => 'settings', 'code' => 'unsupported'];
            }
        }

        return $problems;
    }

    /**
     * How many levels of blocks the deepest of `$models` holds, itself
     * included; a model met again on the way (`$path`) nests without end.
     *
     * @param  list<string>  $models
     * @param  array<string, int>  $depths  depths found so far, by model ID
     * @param  array<string, true>  $path  the models being measured
     */
    private function blockDepth(array $models, FieldTypes $types, array &$depths, array $path): int
    {
        $deepest = 0;

        foreach ($models as $id) {
            if (isset($path[$id])) {
                return PHP_INT_MAX;
            }

            if (! isset($depths[$id])) {
                $inner = 0;

                foreach ($this->model($id)->fields ?? [] as $field) {
                    $type = $types->find($field->type);

                    if ($type instanceof ContainsBlocks) {
                        $inner = max($inner, $this->blockDepth($type->blockModels($field->settings), $types, $depths, $path + [$id => true]));
                    }
                }

                if ($inner === PHP_INT_MAX) {
                    return PHP_INT_MAX;
                }

                $depths[$id] = $inner + 1;
            }

            $deepest = max($deepest, $depths[$id]);
        }

        return $deepest;
    }

    /**
     * The editorial menu as `project.json` keeps it and the hash covers it,
     * before completion; null when it arranges nothing (no menu, or the one
     * a schema without a menu gets, see `Navigation::isDefaultFor`).
     */
    public function storedNavigation(): ?Navigation
    {
        $given = $this->givenNavigation;

        return $given->isEmpty() || $given->isDefaultFor($this->contentModelIds()) ? null : $given;
    }

    /**
     * The model order as `project.json` keeps it and the hash covers it:
     * the lists someone arranged; null when both are API name order.
     */
    public function storedModelOrder(): ?ModelOrder
    {
        $stored = $this->givenModelOrder->storedFor($this->contentModelIds(), $this->blockModelIds());

        return $stored->isEmpty() ? null : $stored;
    }

    /**
     * SHA-256 of the canonical schema, languages and the editorial menu as
     * stored included. Two installations with the same hash have the same
     * structure; migrations use it to check where they start. A schema
     * whose menu arranges nothing hashes as it did before menus existed,
     * and one whose menu predates the media library's entry as it did
     * then: completing it changes nothing until a change saves it. The
     * model order counts only once someone arranges a list.
     */
    public function hash(): string
    {
        $models = $this->models;
        ksort($models);
        $canonical = ['locales' => $this->locales, 'models' => array_values($models)];

        $navigation = $this->storedNavigation();

        if ($navigation !== null) {
            $canonical['navigation'] = $navigation;
        }

        $order = $this->storedModelOrder();

        if ($order !== null) {
            $canonical['modelOrder'] = $order;
        }

        return hash('sha256', CanonicalJson::encode($canonical));
    }
}
