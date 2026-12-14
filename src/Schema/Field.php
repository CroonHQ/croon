<?php

declare(strict_types=1);

namespace Croon\Schema;

use JsonSerializable;

/**
 * One field of a model, as stored in its schema file: what its values are
 * (`type`, `settings`), the rules they follow (`required`, `validations`),
 * how the record editor shows it (`presentation`), when it shows
 * (`condition`, read only by an interpreter a package registers), and how
 * its value may be generated (`generation`, read only by a package too).
 */
final readonly class Field implements JsonSerializable
{
    /**
     * @param  array<string, mixed>  $settings  normalized by the field type
     * @param  array<string, mixed>  $validations  the validations that are on, normalized, by name
     */
    public function __construct(
        public string $id,
        public string $apiKey,
        public string $type,
        public string $label,
        public bool $required,
        public bool $localized,
        public mixed $default,
        public array $settings,
        public array $validations,
        public Presentation $presentation,
        public ?Condition $condition = null,
        public ?Generation $generation = null,
    ) {}

    /**
     * The same field with other settings, already normalized by its type.
     *
     * @param  array<string, mixed>  $settings
     */
    public function withSettings(array $settings): self
    {
        return new self($this->id, $this->apiKey, $this->type, $this->label, $this->required, $this->localized, $this->default, $settings, $this->validations, $this->presentation, $this->condition, $this->generation);
    }

    /**
     * The same field shown only under `$condition`, or always with null.
     */
    public function withCondition(?Condition $condition): self
    {
        return new self($this->id, $this->apiKey, $this->type, $this->label, $this->required, $this->localized, $this->default, $this->settings, $this->validations, $this->presentation, $condition, $this->generation);
    }

    /**
     * The same field generated as `$generation` says, or by nothing with null.
     */
    public function withGeneration(?Generation $generation): self
    {
        return new self($this->id, $this->apiKey, $this->type, $this->label, $this->required, $this->localized, $this->default, $this->settings, $this->validations, $this->presentation, $this->condition, $generation);
    }

    public function hasValidation(string $name): bool
    {
        return array_key_exists($name, $this->validations);
    }

    /**
     * Canonical form, always the same keys in the same order, as plain data
     * that can be changed and read back; `condition` and
     * `generation` only when set.
     *
     * @return array{id: string, apiKey: string, type: string, label: string, required: bool, localized: bool, default: mixed, settings: array<string, mixed>, validations: array<string, mixed>, presentation: array{help: string, placeholder: string, editor: string, width: int}, condition?: array{field: string, values: non-empty-list<string|bool>}, generation?: array{fields: non-empty-list<string>, instruction: string, limit?: int}}
     */
    public function toArray(): array
    {
        $data = [
            'id' => $this->id,
            'apiKey' => $this->apiKey,
            'type' => $this->type,
            'label' => $this->label,
            'required' => $this->required,
            'localized' => $this->localized,
            'default' => $this->default,
            'settings' => $this->settings,
            'validations' => $this->validations,
            'presentation' => $this->presentation->toArray(),
        ];

        if ($this->condition !== null) {
            $data['condition'] = $this->condition->toArray();
        }

        if ($this->generation !== null) {
            $data['generation'] = $this->generation->toArray();
        }

        return $data;
    }

    /**
     * JSON form: settings and validations are always objects, even when empty.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return array_replace($this->toArray(), ['settings' => (object) $this->settings, 'validations' => (object) $this->validations]);
    }
}
