<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * A content model and its fields, in display order. `publicRead` lets the
 * Content API serve its published records without a token; `titleField`
 * names the field records are called by; `layout` arranges the fields in
 * tabs and groups, and then sets their order; `listColumns` chooses the
 * columns of its record list (null for the panel's automatic ones);
 * `newRecordLocales` says which languages its new records start with;
 * `publishOnSave` makes saving a record publish it too, with no drafts, for
 * content such as settings, footers, and menus (not for blocks);
 * `incompleteDrafts` lets drafts be saved before they are complete;
 * `allLocalesRequired` makes every record be written in every public
 * language; `previewImageField` names the media field whose first image
 * shows next to records in lists; `defaultOrder` lists its records when
 * nobody asks for another order; `seoFallbacks` names the fields that
 * describe a record's page where its SEO field is empty; `personalData`
 * marks a model whose records hold personal data (form submissions,
 * subscribers), which export packages leave out unless asked; a form
 * always holds it, without saying so in its file.
 */
final readonly class Model implements JsonSerializable
{
    /** @var list<Field> */
    public array $fields;

    /** Tabs and groups; empty when the model has none. */
    public Layout $layout;

    /** Always true for a form, whose records are what visitors send. */
    public bool $personalData;

    /**
     * @param  list<Field>  $fields
     */
    public function __construct(
        public string $id,
        public string $apiKey,
        public ModelKind $kind,
        public string $label,
        public string $description,
        array $fields = [],
        public bool $publicRead = false,
        public ?string $titleField = null,
        Layout $layout = new Layout(),
        public ?ListColumns $listColumns = null,
        public NewRecordLocales $newRecordLocales = NewRecordLocales::All,
        public bool $publishOnSave = false,
        public bool $incompleteDrafts = false,
        public bool $allLocalesRequired = false,
        public ?string $previewImageField = null,
        public ?DefaultOrder $defaultOrder = null,
        public ?SeoFallbacks $seoFallbacks = null,
        bool $personalData = false,
    ) {
        $this->personalData = $personalData || $kind->holdsSubmissions();
        $this->layout = $layout->hasSections() ? $layout : new Layout();
        $this->fields = $layout->items === [] ? $fields : $layout->order($fields);
    }

    public function field(string $id): ?Field
    {
        foreach ($this->fields as $field) {
            if ($field->id === $id) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Inserts or replaces a field. A new field goes at `$position` among the
     * fields or, when the model has tabs or groups, inside the section
     * `$sectionId` (or the top level); past the end, it goes last. API names
     * must differ in more than letter case, as model names do.
     *
     * @throws ValidationFailed when another field already has its API name, or the section does not exist
     */
    public function withField(Field $field, ?int $position = null, ?string $sectionId = null): self
    {
        $others = array_values(array_filter($this->fields, static fn(Field $existing): bool => $existing->id !== $field->id));

        foreach ($others as $other) {
            if (strcasecmp($other->apiKey, $field->apiKey) === 0) {
                throw new ValidationFailed(['apiKey' => 'taken']);
            }
        }

        $index = array_search($field->id, array_map(static fn(Field $existing): string => $existing->id, $this->fields), true);

        if ($index === false && $this->layout->hasSections()) {
            return $this->with([...$others, $field], $this->layout->insert($field->id, $sectionId, $position));
        }

        if ($sectionId !== null) {
            throw new ValidationFailed(['section' => 'invalid']);
        }

        $position ??= $index === false ? count($others) : $index;
        array_splice($others, max(0, min($position, count($others))), 0, [$field]);

        return $this->withFields($others);
    }

    /**
     * Removes a field, from the layout and the list columns too; a model
     * named after it goes back to the default title, and so do the preview
     * image, the default order, and the SEO fallbacks that name it.
     * Settings of other fields that refer to it (the source of a slug) are
     * removed, and so are the conditions that name it: their fields and
     * groups show always. Fields generated from it keep starting from the
     * others they name, and are not generated when it was the only one.
     */
    public function withoutField(string $id, FieldTypes $types): self
    {
        $fields = [];

        foreach ($this->fields as $field) {
            if ($field->id === $id) {
                continue;
            }

            $references = $types->find($field->type)?->referencedFields($field->settings) ?? [];
            $settings = array_diff_key($field->settings, array_flip(array_keys($references, $id, true)));
            $field = $settings === $field->settings ? $field : $field->withSettings($settings);
            $fields[] = $field->generation === null ? $field : $field->withGeneration($field->generation->without($id));
        }

        $without = new self(
            $this->id,
            $this->apiKey,
            $this->kind,
            $this->label,
            $this->description,
            $fields,
            $this->publicRead,
            $this->titleField === $id ? null : $this->titleField,
            $this->layout->without($id),
            $this->listColumns?->without($id),
            $this->newRecordLocales,
            $this->publishOnSave,
            $this->incompleteDrafts,
            $this->allLocalesRequired,
            $this->previewImageField === $id ? null : $this->previewImageField,
            $this->defaultOrder?->uses($id) === true ? null : $this->defaultOrder,
            $this->seoFallbacks?->without($id),
            $this->personalData,
        );

        return $without->withoutConditionsOn($id);
    }

    /**
     * The same model without the conditions of fields and groups that name
     * `$fieldId`, such as once that field is removed or converted: they
     * show always.
     */
    public function withoutConditionsOn(string $fieldId): self
    {
        $fields = array_map(
            static fn(Field $field): Field => $field->condition?->field === $fieldId ? $field->withCondition(null) : $field,
            $this->fields,
        );

        return $this->with($fields, $this->layout->withoutConditionsOn($fieldId));
    }

    /**
     * Whether any field or layout group of the model has a condition.
     */
    public function hasConditions(): bool
    {
        foreach ($this->fields as $field) {
            if ($field->condition !== null) {
                return true;
            }
        }

        foreach ($this->layout->groups() as $group) {
            if ($group->condition !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Field>  $fields
     */
    public function withFields(array $fields): self
    {
        return $this->with($fields, $this->layout);
    }

    /**
     * Canonical form, always the same keys in the same order, as plain data
     * that can be changed and read back. `newRecordLocales` appears only when
     * it is not `all`, `publishOnSave`, `incompleteDrafts`,
     * `allLocalesRequired`, and `personalData` only when true (never for a
     * form, which always holds personal data), and `titleField`,
     * `previewImageField`, `layout`, `listColumns`, `defaultOrder`, and
     * `seoFallbacks` only when set.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'id' => $this->id,
            'apiKey' => $this->apiKey,
            'kind' => $this->kind->value,
            'label' => $this->label,
            'description' => $this->description,
            'publicRead' => $this->publicRead,
        ];

        if ($this->newRecordLocales !== NewRecordLocales::All) {
            $data['newRecordLocales'] = $this->newRecordLocales->value;
        }

        if ($this->publishOnSave) {
            $data['publishOnSave'] = true;
        }

        if ($this->incompleteDrafts) {
            $data['incompleteDrafts'] = true;
        }

        if ($this->allLocalesRequired) {
            $data['allLocalesRequired'] = true;
        }

        if ($this->personalData && ! $this->kind->holdsSubmissions()) {
            $data['personalData'] = true;
        }

        if ($this->titleField !== null) {
            $data['titleField'] = $this->titleField;
        }

        if ($this->previewImageField !== null) {
            $data['previewImageField'] = $this->previewImageField;
        }

        $data['fields'] = array_map(static fn(Field $field): array => $field->toArray(), $this->fields);

        if ($this->layout->hasSections()) {
            $data['layout'] = $this->layout->toArray();
        }

        if ($this->listColumns !== null) {
            $data['listColumns'] = $this->listColumns->toArray();
        }

        if ($this->defaultOrder !== null) {
            $data['defaultOrder'] = $this->defaultOrder->toArray();
        }

        if ($this->seoFallbacks !== null) {
            $data['seoFallbacks'] = $this->seoFallbacks->toArray();
        }

        return $data;
    }

    /**
     * JSON form, as written to the model's schema file.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $json = array_replace($this->toArray(), ['fields' => $this->fields]);

        return $this->layout->hasSections() ? array_replace($json, ['layout' => $this->layout]) : $json;
    }

    /**
     * @param  list<Field>  $fields
     */
    private function with(array $fields, Layout $layout): self
    {
        return new self(
            $this->id,
            $this->apiKey,
            $this->kind,
            $this->label,
            $this->description,
            $fields,
            $this->publicRead,
            $this->titleField,
            $layout,
            $this->listColumns,
            $this->newRecordLocales,
            $this->publishOnSave,
            $this->incompleteDrafts,
            $this->allLocalesRequired,
            $this->previewImageField,
            $this->defaultOrder,
            $this->seoFallbacks,
            $this->personalData,
        );
    }
}
