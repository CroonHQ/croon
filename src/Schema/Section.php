<?php

declare(strict_types=1);

namespace Croon\Schema;

use JsonSerializable;

/**
 * A tab or a group in a model's layout, holding field IDs and, in a tab,
 * groups. Only groups can start `collapsed` in the record editor, and
 * only groups have a `condition` (see `Condition`) that shows them.
 */
final readonly class Section implements JsonSerializable
{
    /**
     * @param  list<string|Section>  $items  field IDs and nested sections, in order
     */
    public function __construct(
        public string $id,
        public SectionKind $kind,
        public string $label,
        public bool $collapsed = false,
        public array $items = [],
        public ?Condition $condition = null,
    ) {}

    /**
     * @param  list<string|Section>  $items
     */
    public function withItems(array $items): self
    {
        return new self($this->id, $this->kind, $this->label, $this->collapsed, $items, $this->condition);
    }

    public function withCondition(?Condition $condition): self
    {
        return new self($this->id, $this->kind, $this->label, $this->collapsed, $this->items, $condition);
    }

    /**
     * The IDs of the fields it holds, those of its groups included, in
     * order.
     *
     * @return list<string>
     */
    public function fieldIds(): array
    {
        $ids = [];

        foreach ($this->items as $item) {
            $ids = is_string($item) ? [...$ids, $item] : [...$ids, ...$item->fieldIds()];
        }

        return $ids;
    }

    /**
     * Canonical form: `collapsed` only on groups, and `condition` only on
     * groups that have one.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $items = array_map(static fn(string|Section $item): string|array => is_string($item) ? $item : $item->toArray(), $this->items);

        if ($this->kind !== SectionKind::Group) {
            return ['id' => $this->id, 'kind' => $this->kind->value, 'label' => $this->label, 'items' => $items];
        }

        return ['id' => $this->id, 'kind' => $this->kind->value, 'label' => $this->label, 'collapsed' => $this->collapsed]
            + ($this->condition === null ? [] : ['condition' => $this->condition->toArray()])
            + ['items' => $items];
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
