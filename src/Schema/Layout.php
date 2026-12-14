<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * How a model's fields are arranged in the record editor: field IDs, groups
 * of fields, and tabs. Fields and groups at the top level come first and
 * show above the tabs; groups sit at the top level or inside a tab, never
 * inside another group, and a group may show only under a condition. A
 * layout lists every field once; without sections it is left out, and the
 * order of the fields is the layout.
 */
final readonly class Layout implements JsonSerializable
{
    /**
     * @param  list<string|Section>  $items
     */
    public function __construct(public array $items = []) {}

    /**
     * Reads a layout from decoded JSON (a schema file or operation input),
     * which must list each of `$fieldIds` exactly once.
     *
     * @param  list<string>  $fieldIds
     *
     * @throws ValidationFailed keyed by JSON path, such as `layout.2.items.0`
     */
    public static function read(mixed $data, array $fieldIds): self
    {
        if (! is_array($data) || ! array_is_list($data)) {
            throw new ValidationFailed(['layout' => 'invalid']);
        }

        $errors = [];
        $seen = ['fields' => [], 'sections' => []];
        $items = self::readItems($data, 'layout', null, $fieldIds, $seen, $errors);

        if ($errors === [] && array_diff($fieldIds, $seen['fields']) !== []) {
            $errors['layout'] = 'missing_field';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return new self($items);
    }

    /**
     * Gives every section of decoded layout input that has no `id` a new one,
     * so clients can add tabs and groups without making up IDs.
     */
    public static function withGeneratedIds(mixed $data): mixed
    {
        if (! is_array($data) || ! array_is_list($data)) {
            return $data;
        }

        return array_map(static function (mixed $item): mixed {
            if (! is_array($item) || array_is_list($item)) {
                return $item;
            }

            if (array_key_exists('items', $item)) {
                $item['items'] = self::withGeneratedIds($item['items']);
            }

            return array_key_exists('id', $item) ? $item : ['id' => Ids::section()] + $item;
        }, $data);
    }

    /**
     * Whether the layout has any tab or group; a layout without them is not
     * written, since the order of the fields says the same.
     */
    public function hasSections(): bool
    {
        foreach ($this->items as $item) {
            if ($item instanceof Section) {
                return true;
            }
        }

        return false;
    }

    /**
     * Field IDs in the order the editor shows them: depth first.
     *
     * @return list<string>
     */
    public function fieldIds(): array
    {
        return self::idsOf($this->items);
    }

    /**
     * `$fields` in layout order; fields the layout does not list go last.
     *
     * @param  list<Field>  $fields
     * @return list<Field>
     */
    public function order(array $fields): array
    {
        $byId = array_column($fields, null, 'id');
        $ordered = [];

        foreach ($this->fieldIds() as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }

        return [...$ordered, ...array_values($byId)];
    }

    /**
     * Places a new field in the section `$sectionId` (a tab or a group), or at
     * the top level, at `$position` inside it; past the end, or without a
     * position, it goes last. At the top level, fields stay above the tabs.
     *
     * @throws ValidationFailed when the section does not exist
     */
    public function insert(string $fieldId, ?string $sectionId, ?int $position): self
    {
        if ($sectionId === null) {
            $limit = 0;

            while (isset($this->items[$limit]) && ! self::isTab($this->items[$limit])) {
                $limit++;
            }

            return new self(self::spliced($this->items, $fieldId, $position, $limit));
        }

        $found = false;
        $items = self::insertInto($this->items, $fieldId, $sectionId, $position, $found);

        if (! $found) {
            throw new ValidationFailed(['section' => 'invalid']);
        }

        return new self($items);
    }

    public function without(string $fieldId): self
    {
        return new self(self::itemsWithout($this->items, $fieldId));
    }

    /**
     * The groups, by their JSON path in the layout (`layout.0`,
     * `layout.2.items.1`), as errors name them.
     *
     * @return array<string, Section>
     */
    public function groups(): array
    {
        return self::groupsIn($this->items, 'layout');
    }

    /**
     * The group that holds `$fieldId`, or null for a field outside groups.
     */
    public function groupOf(string $fieldId): ?Section
    {
        foreach ($this->groups() as $group) {
            if (in_array($fieldId, $group->items, true)) {
                return $group;
            }
        }

        return null;
    }

    /**
     * The same layout without the conditions of groups that name
     * `$fieldId`: those groups show always.
     */
    public function withoutConditionsOn(string $fieldId): self
    {
        return new self(self::itemsWithoutConditionsOn($this->items, $fieldId));
    }

    /**
     * @return list<string|array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(static fn(string|Section $item): string|array => is_string($item) ? $item : $item->toArray(), $this->items);
    }

    /**
     * @return list<string|Section>
     */
    public function jsonSerialize(): array
    {
        return $this->items;
    }

    /**
     * @param  list<mixed>  $data
     * @param  list<string>  $fieldIds
     * @param  array{fields: list<string>, sections: list<string>}  $seen
     * @param  array<string, string>  $errors
     * @return list<string|Section>
     */
    private static function readItems(array $data, string $path, ?SectionKind $parent, array $fieldIds, array &$seen, array &$errors): array
    {
        $items = [];
        $afterTab = false;

        foreach ($data as $index => $item) {
            $itemPath = "{$path}.{$index}";
            $isTab = is_array($item) && ($item['kind'] ?? null) === SectionKind::Tab->value;

            if ($parent === null && $afterTab && ! $isTab) {
                $errors[$itemPath] = 'tab_position';
            }

            $afterTab = $afterTab || $isTab;

            if (is_string($item)) {
                if (! in_array($item, $fieldIds, true)) {
                    $errors[$itemPath] ??= 'unknown_field';
                } elseif (in_array($item, $seen['fields'], true)) {
                    $errors[$itemPath] ??= 'duplicate';
                } else {
                    $seen['fields'][] = $item;
                    $items[] = $item;
                }
            } elseif (is_array($item) && ! array_is_list($item)) {
                $section = self::readSection($item, $itemPath, $parent, $fieldIds, $seen, $errors);

                if ($section !== null) {
                    $items[] = $section;
                }
            } else {
                $errors[$itemPath] ??= 'invalid';
            }
        }

        return $items;
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $fieldIds
     * @param  array{fields: list<string>, sections: list<string>}  $seen
     * @param  array<string, string>  $errors
     */
    private static function readSection(array $data, string $path, ?SectionKind $parent, array $fieldIds, array &$seen, array &$errors): ?Section
    {
        $kind = is_string($data['kind'] ?? null) ? SectionKind::tryFrom($data['kind']) : null;

        if ($kind === null) {
            $errors["{$path}.kind"] = array_key_exists('kind', $data) ? 'invalid' : 'required';

            return null;
        }

        // Tabs only at the top level; groups at the top level or in a tab.
        if ($parent === SectionKind::Group || ($parent === SectionKind::Tab && $kind === SectionKind::Tab)) {
            $errors[$path] = 'nesting';
        }

        $id = $data['id'] ?? null;

        if (! is_string($id) || preg_match(Ids::SECTION_PATTERN, $id) !== 1) {
            $errors["{$path}.id"] = $id === null ? 'required' : 'invalid';
        } elseif (in_array($id, $seen['sections'], true)) {
            $errors["{$path}.id"] = 'duplicate';
        } else {
            $seen['sections'][] = $id;
        }

        $label = is_string($data['label'] ?? null) ? trim($data['label']) : null;

        if ($label === null && array_key_exists('label', $data)) {
            $errors["{$path}.label"] = 'invalid';
        } elseif ($label === null || $label === '') {
            $errors["{$path}.label"] = 'required';
        } elseif (mb_strlen($label) > SchemaReader::MAXIMUM_LABEL_LENGTH) {
            $errors["{$path}.label"] = 'too_long';
        }

        $collapsed = $data['collapsed'] ?? false;

        if ($kind === SectionKind::Tab && array_key_exists('collapsed', $data)) {
            $errors["{$path}.collapsed"] = 'unknown';
        } elseif (! is_bool($collapsed)) {
            $errors["{$path}.collapsed"] = 'invalid';
        }

        $condition = null;

        // Only groups show under a condition; null, as operations send it, means none.
        if ($kind === SectionKind::Tab && array_key_exists('condition', $data)) {
            $errors["{$path}.condition"] = 'unknown';
        } elseif (($data['condition'] ?? null) !== null) {
            try {
                $condition = Condition::read($data['condition'], "{$path}.condition");
            } catch (ValidationFailed $exception) {
                $errors += $exception->errors;
            }
        }

        $itemsData = $data['items'] ?? [];
        $items = [];

        if (! is_array($itemsData) || ! array_is_list($itemsData)) {
            $errors["{$path}.items"] = 'invalid';
        } else {
            $items = self::readItems($itemsData, "{$path}.items", $kind, $fieldIds, $seen, $errors);
        }

        foreach (array_keys($data) as $key) {
            if (! in_array($key, ['id', 'kind', 'label', 'collapsed', 'condition', 'items'], true)) {
                $errors["{$path}.{$key}"] = 'unknown';
            }
        }

        return new Section(is_string($id) ? $id : '', $kind, $label ?? '', $collapsed === true, $items, $condition);
    }

    /**
     * @param  list<string|Section>  $items
     * @return array<string, Section>
     */
    private static function groupsIn(array $items, string $path): array
    {
        $groups = [];

        foreach ($items as $index => $item) {
            if (is_string($item)) {
                continue;
            }

            if ($item->kind === SectionKind::Group) {
                $groups["{$path}.{$index}"] = $item;
            } else {
                $groups += self::groupsIn($item->items, "{$path}.{$index}.items");
            }
        }

        return $groups;
    }

    /**
     * @param  list<string|Section>  $items
     * @return list<string|Section>
     */
    private static function itemsWithoutConditionsOn(array $items, string $fieldId): array
    {
        return array_map(static function (string|Section $item) use ($fieldId): string|Section {
            if (is_string($item)) {
                return $item;
            }

            $item = $item->withItems(self::itemsWithoutConditionsOn($item->items, $fieldId));

            return $item->condition?->field === $fieldId ? $item->withCondition(null) : $item;
        }, $items);
    }

    private static function isTab(string|Section $item): bool
    {
        return $item instanceof Section && $item->kind === SectionKind::Tab;
    }

    /**
     * @param  list<string|Section>  $items
     * @return list<string>
     */
    private static function idsOf(array $items): array
    {
        $ids = [];

        foreach ($items as $item) {
            $ids = is_string($item) ? [...$ids, $item] : [...$ids, ...self::idsOf($item->items)];
        }

        return $ids;
    }

    /**
     * @param  list<string|Section>  $items
     * @return list<string|Section>
     */
    private static function spliced(array $items, string $fieldId, ?int $position, int $limit): array
    {
        array_splice($items, max(0, min($position ?? $limit, $limit)), 0, [$fieldId]);

        return $items;
    }

    /**
     * @param  list<string|Section>  $items
     * @return list<string|Section>
     */
    private static function insertInto(array $items, string $fieldId, string $sectionId, ?int $position, bool &$found): array
    {
        foreach ($items as $index => $item) {
            if (is_string($item)) {
                continue;
            }

            if ($item->id === $sectionId) {
                $found = true;
                $items[$index] = $item->withItems(self::spliced($item->items, $fieldId, $position, count($item->items)));
            } else {
                $items[$index] = $item->withItems(self::insertInto($item->items, $fieldId, $sectionId, $position, $found));
            }
        }

        return $items;
    }

    /**
     * @param  list<string|Section>  $items
     * @return list<string|Section>
     */
    private static function itemsWithout(array $items, string $fieldId): array
    {
        $kept = [];

        foreach ($items as $item) {
            if (is_string($item)) {
                if ($item !== $fieldId) {
                    $kept[] = $item;
                }
            } else {
                $kept[] = $item->withItems(self::itemsWithout($item->items, $fieldId));
            }
        }

        return $kept;
    }
}
