<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Auth\ContentScope;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\AssetRules;
use Croon\Schema\FieldTypes\ContainsBlocks;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\JsonType;
use Croon\Schema\FieldTypes\ReferencesAssets;
use Croon\Schema\FieldTypes\ReferencesRecords;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Schema\Validations\Validations;
use Croon\Support\JsonObjects;

/**
 * One value of a field, in one language, with the blocks it may hold: a
 * field whose type holds blocks (`ContainsBlocks`), such as modular
 * content, holds block instances whose values are checked, stored, and
 * read with their block model's fields exactly as a record's values are,
 * at any depth.
 * Input and editors key the values of a block by API name; they are stored
 * by field ID, so renaming a field never touches content. Input may name a
 * block's model by ID or by API name, as sites read it; the ID is stored.
 * Errors inside a block are keyed by its place: `sections.0.title`, or
 * `sections.ca.0.title` in a translated field. A field a block's values
 * hide (see `HiddenFields`) is neither required nor checked against its
 * validations there.
 */
final readonly class FieldValues
{
    /**
     * Error codes of content that is valid but not finished yet: a text
     * below its minimum length, fewer blocks than the field's minimum.
     * Drafts of models that save incomplete drafts may hold them until
     * they are published.
     */
    public const array INCOMPLETE = ['too_short', 'too_few'];

    private HiddenFields $hidden;

    public function __construct(
        private FieldTypes $types,
    ) {
        $this->hidden = new HiddenFields($types->conditions(), $types);
    }

    /**
     * A value as it is stored, checked against its field's type and
     * validations and cleaned by its type, or null for no value (also when
     * it is refused: the error is added to `$errors` under `$key`). With
     * `$complete` false, values that are only unfinished (`INCOMPLETE`)
     * are kept, here and inside its blocks. A field that is not `$shown`
     * (hidden by a condition) is only checked against its type, unfinished
     * or not, and so is everything inside its blocks. The value may hold
     * objects (see `JsonObjects`), which JSON fields keep.
     *
     * @param  array<string, string>  $errors
     */
    public function store(Field $field, mixed $value, Schema $schema, string $key, array &$errors, bool $complete = true, bool $shown = true): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        $type = $this->types->find($field->type);
        // Only JSON fields keep held objects, at any depth of blocks.
        $value = match (true) {
            $type instanceof JsonType => $value,
            $type instanceof ContainsBlocks => self::blockInput($value),
            default => JsonObjects::plain($value),
        };

        if ($value === []) {
            return null;
        }

        $error = $type === null ? 'invalid' : $type->validate($value, $field->settings);

        if ((! $complete || ! $shown) && in_array($error, self::INCOMPLETE, true)) {
            $error = null;
        }

        // Rules apply to the value as it is stored, such as sanitized HTML.
        if ($error === null && $type !== null) {
            $value = $type->normalizeValue($value, $field->settings);
            $validations = match (true) {
                ! $shown => [],
                $complete => $field->validations,
                default => Validations::forIncomplete($field->validations),
            };
            $error = $value === null ? null : $this->types->validations()->check($value, $validations);
        }

        if ($error !== null) {
            $errors[$key] = $error;

            return null;
        }

        if ($value === null || ! $type instanceof ContainsBlocks) {
            return $value;
        }

        $blocks = [];
        $allowed = $type->blockModels($field->settings);

        foreach ($type->blocks($value, $field->settings) as $index => $block) {
            $block['type'] = self::blockModelId($block['type'], $allowed, $schema);

            // A model the field no longer accepts (or that is gone) names the block to remove.
            if (! in_array($block['type'], $allowed, true) || $schema->model($block['type'])?->kind !== ModelKind::Block) {
                $errors["{$key}.{$index}"] = 'block_not_allowed';
            }

            $blocks[] = ['id' => $block['id'], 'type' => $block['type'], 'values' => $this->storeBlock($block, $schema, "{$key}.{$index}", $errors, $complete, $shown)];
        }

        return $type->withBlocks($value, $blocks, $field->settings);
    }

    /**
     * A stored value as editors read it: the values of its blocks keyed
     * by API name, as an object even when empty, so it encodes as JSON
     * the way it is sent back.
     */
    public function forEditor(Field $field, mixed $value, Schema $schema): mixed
    {
        return $this->keyedByApiName($field, $value, $schema, true);
    }

    /**
     * A stored value as `apply()` takes it, to check it again: the values
     * of its blocks keyed by API name, as decoded JSON holds them.
     */
    public function asInput(Field $field, mixed $value, Schema $schema): mixed
    {
        return $this->keyedByApiName($field, $value, $schema, false);
    }

    /**
     * A stored value with the values of its blocks keyed by API name, at
     * any depth; `$asObjects` makes each block's values an object, and opens
     * the objects JSON fields hold.
     */
    private function keyedByApiName(Field $field, mixed $value, Schema $schema, bool $asObjects): mixed
    {
        $type = $this->types->find($field->type);

        if ($type instanceof JsonType && $asObjects) {
            return $type->open($value);
        }

        if ($value === null || ! $type instanceof ContainsBlocks) {
            return $value;
        }

        $blocks = [];

        foreach ($type->blocks($value, $field->settings) as $block) {
            $values = [];

            foreach ($schema->model($block['type'])->fields ?? [] as $inner) {
                if (array_key_exists($inner->id, $block['values'])) {
                    $values[$inner->apiKey] = $this->keyedByApiName($inner, $block['values'][$inner->id], $schema, $asObjects);
                }
            }

            $blocks[] = ['id' => $block['id'], 'type' => $block['type'], 'values' => $asObjects ? (object) $values : $values];
        }

        return $type->withBlocks($value, $blocks, $field->settings);
    }

    /**
     * Required fields without a value inside the blocks of a stored value,
     * keyed below `$key` (`sections.0.title`), at any depth; those the
     * block's values hide are not required.
     *
     * @return array<string, string>
     */
    public function missingInside(Field $field, mixed $value, Schema $schema, string $key): array
    {
        $type = $this->types->find($field->type);
        $missing = [];

        if ($value === null || ! $type instanceof ContainsBlocks) {
            return [];
        }

        foreach ($type->blocks($value, $field->settings) as $index => $block) {
            $hidden = $this->hiddenIn($block, $schema);

            foreach ($schema->model($block['type'])->fields ?? [] as $inner) {
                if (in_array($inner->id, $hidden, true)) {
                    continue;
                }

                $innerKey = "{$key}.{$index}.{$inner->apiKey}";
                $innerValue = $block['values'][$inner->id] ?? null;

                if ($innerValue === null && $this->types->requires($inner) && $this->types->provides($inner)) {
                    $missing[$innerKey] = 'required';
                } else {
                    $missing += $this->missingInside($inner, $innerValue, $schema, $innerKey);
                }
            }
        }

        return $missing;
    }

    /**
     * What keeps one stored value of a field from being finished, at any
     * depth of its blocks: values below their minimum length (`too_short`)
     * and fewer blocks than a field's minimum (`too_few`), keyed as when
     * saving (`$key`, then `sections.0.title`). Other rules were checked
     * when the value was saved. Fields the blocks' values hide need not be
     * finished.
     *
     * @return array<string, string>
     */
    public function incomplete(Field $field, mixed $value, Schema $schema, string $key): array
    {
        $found = [];

        $this->visit($field, $value, $schema, function (Field $visited, mixed $visitedValue, string $place) use (&$found): void {
            $type = $this->types->find($visited->type);

            // A field whose type is missing is locked, its values unchecked.
            if ($type === null) {
                return;
            }

            $error = $type->validate($visitedValue, $visited->settings) ?? $this->types->validations()->check($visitedValue, $visited->validations);

            if (in_array($error, self::INCOMPLETE, true)) {
                $found[$place] = (string) $error;
            }
        }, $key, shownOnly: true);

        return $found;
    }

    /**
     * The records a stored value points at (shared, or in every language),
     * the field's own and those of the fields inside its blocks, each with
     * the models it may belong to and the error key of the value that holds
     * it: the field's API name for its own, the place inside its blocks
     * otherwise (`sections.0.link`, `sections.ca.0.link`).
     *
     * @return list<array{key: string, models: list<string>, ids: list<string>}>
     */
    public function recordReferences(Field $field, mixed $value, Schema $schema): array
    {
        $references = [];

        foreach (self::perLocaleKeys($field, $value) as [$key, $single]) {
            $this->visit($field, $single, $schema, function (Field $visited, mixed $visitedValue, string $place) use (&$references, $field): void {
                $type = $this->types->find($visited->type);
                $ids = $type instanceof ReferencesRecords ? $type->recordIds($visitedValue, $visited->settings) : [];

                if ($type instanceof ReferencesRecords && $ids !== []) {
                    $references[] = ['key' => $visited === $field ? $field->apiKey : $place, 'models' => $type->recordModels($visited->settings), 'ids' => $ids];
                }
            }, $key);
        }

        return $references;
    }

    /**
     * The assets a stored value holds (shared, or in every language), the
     * field's own and those of the fields inside its blocks, each
     * with the rules of the field that holds it and its error key, as for
     * `recordReferences()`.
     *
     * @return list<array{key: string, rules: AssetRules, ids: list<string>}>
     */
    public function assetReferences(Field $field, mixed $value, Schema $schema): array
    {
        $references = [];

        foreach (self::perLocaleKeys($field, $value) as [$key, $single]) {
            $this->visit($field, $single, $schema, function (Field $visited, mixed $visitedValue, string $place) use (&$references, $field): void {
                $type = $this->types->find($visited->type);
                $ids = $type instanceof ReferencesAssets ? $type->assetIds($visitedValue, $visited->settings) : [];

                if ($type instanceof ReferencesAssets && $ids !== []) {
                    $references[] = ['key' => $visited === $field ? $field->apiKey : $place, 'rules' => $type->assetRules($visited->settings), 'ids' => $ids];
                }
            }, $key);
        }

        return $references;
    }

    /**
     * Every record and asset ID that one stored value of a field holding
     * blocks points at, at any depth, each once: what the value index
     * keeps for it, so links and asset usage find them.
     *
     * @return list<string>
     */
    public function linkedIds(Field $field, mixed $value, Schema $schema): array
    {
        $ids = [];

        $this->visit($field, $value, $schema, function (Field $visited, mixed $visitedValue) use (&$ids): void {
            $type = $this->types->find($visited->type);
            $records = $type instanceof ReferencesRecords ? $type->recordIds($visitedValue, $visited->settings) : [];
            $assets = $type instanceof ReferencesAssets ? $type->assetIds($visitedValue, $visited->settings) : [];

            foreach ([...$records, ...$assets] as $id) {
                $ids[$id] = $id;
            }
        });

        return array_values($ids);
    }

    /**
     * The field and every field its values may hold through blocks, at any
     * depth, each once: what decides whether a field can link to a model or
     * hold an asset.
     *
     * @return list<Field>
     */
    public function nestedFields(Field $field, Schema $schema): array
    {
        $fields = [$field];
        $models = [];
        $pending = [$field];

        while (($current = array_shift($pending)) !== null) {
            $type = $this->types->find($current->type);

            foreach ($type instanceof ContainsBlocks ? $type->blockModels($current->settings) : [] as $modelId) {
                $model = $schema->model($modelId);

                if ($model === null || isset($models[$modelId])) {
                    continue;
                }

                $models[$modelId] = true;
                $fields = [...$fields, ...$model->fields];
                $pending = [...$pending, ...$model->fields];
            }
        }

        return $fields;
    }

    /**
     * The IDs of the fields that may link to records of `$modelIds`, theirs
     * or through the blocks they hold, in the models `$scope` reads: where
     * the value index holds the records that link to a record.
     *
     * @param  list<string>  $modelIds
     * @return list<string>
     */
    public function linkingFields(Schema $schema, array $modelIds, ContentScope $scope): array
    {
        $fieldIds = [];

        foreach ($schema->models() as $source) {
            if (! $source->kind->holdsContent() || ! $scope->reads($source->id)) {
                continue;
            }

            foreach ($source->fields as $field) {
                foreach ($this->nestedFields($field, $schema) as $nested) {
                    $type = $this->types->find($nested->type);

                    if ($type instanceof ReferencesRecords && array_intersect($modelIds, $type->recordModels($nested->settings)) !== []) {
                        $fieldIds[] = $field->id;

                        break;
                    }
                }
            }
        }

        return $fieldIds;
    }

    /**
     * Calls `$visit` with one stored value of a field (in one language),
     * then with every value inside its blocks, depth first, each with its
     * error key: `$key` for the field's own, then its place in the blocks.
     * With `$shownOnly`, values of fields their block's values hide are
     * left out, with what they hold.
     *
     * @param  callable(Field, mixed, string): void  $visit
     */
    public function visit(Field $field, mixed $value, Schema $schema, callable $visit, string $key = '', bool $shownOnly = false): void
    {
        if ($value === null) {
            return;
        }

        $key = $key === '' ? $field->apiKey : $key;
        $visit($field, $value, $key);
        $type = $this->types->find($field->type);

        foreach ($type instanceof ContainsBlocks ? $type->blocks($value, $field->settings) : [] as $index => $block) {
            $hidden = $shownOnly ? $this->hiddenIn($block, $schema) : [];

            foreach ($schema->model($block['type'])->fields ?? [] as $inner) {
                if (! in_array($inner->id, $hidden, true)) {
                    $this->visit($inner, $block['values'][$inner->id] ?? null, $schema, $visit, "{$key}.{$index}.{$inner->apiKey}", $shownOnly);
                }
            }
        }
    }

    /**
     * The IDs of the fields a stored block's values hide.
     *
     * @param  array{id: string, type: string, values: array<mixed>}  $block
     * @return list<string>
     */
    private function hiddenIn(array $block, Schema $schema): array
    {
        $model = $schema->model($block['type']);

        return $model === null ? [] : $this->hidden->of($model, self::byFieldId($block['values']), null);
    }

    /**
     * @param  array<mixed>  $values
     * @return array<string, mixed>
     */
    private static function byFieldId(array $values): array
    {
        return array_filter($values, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The stored values of a field with the error key of each: one per
     * language for a translated field (`sections.ca`), or its one shared
     * value (`sections`).
     *
     * @return list<array{0: string, 1: mixed}>
     */
    private static function perLocaleKeys(Field $field, mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (! $field->localized || ! is_array($value)) {
            return [[$field->apiKey, $value]];
        }

        $values = [];

        foreach ($value as $locale => $single) {
            $values[] = ["{$field->apiKey}.{$locale}", $single];
        }

        return $values;
    }

    /**
     * The ID of the block model a block names by ID or, as sites read it,
     * by API name, looked up among the field's block models only; any
     * other name is returned as it came, for the caller to refuse.
     *
     * @param  list<string>  $allowed
     */
    private static function blockModelId(string $type, array $allowed, Schema $schema): string
    {
        foreach ($allowed as $modelId) {
            if ($schema->model($modelId)?->apiKey === $type) {
                return $modelId;
            }
        }

        return $type;
    }

    /**
     * The input of a field that holds blocks, with held objects as arrays
     * everywhere but inside the values of its blocks, whose own fields
     * decide.
     */
    private static function blockInput(mixed $value): mixed
    {
        $value = JsonObjects::members($value);

        if (! is_array($value)) {
            return $value;
        }

        $isBlock = is_string($value['type'] ?? null);

        foreach ($value as $key => $item) {
            $value[$key] = $isBlock && $key === 'values' ? JsonObjects::members($item) : self::blockInput($item);
        }

        return $value;
    }

    /**
     * The values of one block, sent by API name, as they are stored. Only
     * the values sent are kept, so a block's values are always replaced as
     * a whole. Which of its fields they hide is worked out on the values
     * sent, first stored with no validations checked; those are then
     * checked against their type only (see `store()`).
     *
     * @param  array{id: string, type: string, values: array<mixed>}  $block
     * @param  array<string, string>  $errors
     * @return array<string, mixed>
     */
    private function storeBlock(array $block, Schema $schema, string $key, array &$errors, bool $complete, bool $shown): array
    {
        $model = $schema->model($block['type']);
        $hidden = [];

        if ($shown && $model !== null && $this->hidden->canHide($model)) {
            $unchecked = [];
            $hidden = $this->hidden->of($model, $this->blockValues($block, $model, $schema, $key, $unchecked, $complete, false, []), null);
        }

        return $this->blockValues($block, $model, $schema, $key, $errors, $complete, $shown, $hidden);
    }

    /**
     * @param  array{id: string, type: string, values: array<mixed>}  $block
     * @param  array<string, string>  $errors
     * @param  list<string>  $hidden  IDs of the fields checked as hidden ones, besides all of them when not `$shown`
     * @return array<string, mixed>
     */
    private function blockValues(array $block, ?Model $model, Schema $schema, string $key, array &$errors, bool $complete, bool $shown, array $hidden): array
    {
        $fields = $model === null ? [] : array_column($model->fields, null, 'apiKey');
        $values = [];

        foreach ($block['values'] as $apiKey => $input) {
            $inner = $fields[(string) $apiKey] ?? null;

            if ($inner === null) {
                $errors["{$key}.{$apiKey}"] = 'unknown';

                continue;
            }

            // Blocks are saved whole, so a field whose type is missing keeps
            // the value its editor read and sends back, unchecked.
            if (! $this->types->provides($inner)) {
                if ($input !== null) {
                    $values[$inner->id] = JsonObjects::plain($input);
                }

                continue;
            }

            $value = $this->store($inner, $input, $schema, "{$key}.{$apiKey}", $errors, $complete, $shown && ! in_array($inner->id, $hidden, true));

            if ($value !== null) {
                $values[$inner->id] = $value;
            }
        }

        // In the order of the block model's fields, as a record's values.
        $order = $model === null ? [] : array_flip(array_column($model->fields, 'id'));

        return array_replace(array_intersect_key($order, $values), $values);
    }
}
