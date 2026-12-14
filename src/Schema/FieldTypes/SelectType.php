<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\Field;
use Croon\Schema\ModelKind;
use Croon\Support\Lists;

/**
 * One value from a fixed list, or several with `multiple`. Options are
 * `{value, label}` pairs; the value is what the API returns.
 */
final readonly class SelectType implements FieldType, ServesList, TypedForSites, MakesSamples, FitsForms
{
    use IndexesAsText;

    private const string VALUE_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/D';

    public function __construct(private bool $multiple = false) {}

    public function name(): string
    {
        return $this->multiple ? 'multiSelect' : 'select';
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        $literals = [];

        foreach (is_array($settings['options'] ?? null) ? $settings['options'] : [] as $option) {
            if (is_array($option) && is_string($option['value'] ?? null)) {
                $literals[] = "'{$option['value']}'";
            }
        }

        return $literals === [] ? 'string' : implode(' | ', $literals);
    }

    /**
     * One of the options, or one or two of them for a list.
     */
    public function sample(Field $field, SampleSource $source): mixed
    {
        $values = Lists::uniqueStrings(is_array($field->settings['options']) ? array_column($field->settings['options'], 'value') : []) ?? [];

        if ($values === []) {
            return null;
        }

        $first = $source->pick($values);

        if (! $this->multiple) {
            return $first;
        }

        $second = $source->pick($values);

        return $second === $first ? [$first] : [$first, $second];
    }

    public function servesList(array $settings): bool
    {
        return $this->multiple;
    }

    public function normalizeSettings(array $settings): array
    {
        $reader = new Settings($settings);
        $options = $settings['options'] ?? null;
        $normalized = [];

        if (! is_array($options) || $options === [] || ! array_is_list($options)) {
            $reader->fail('options', $options === null ? 'required' : 'invalid');
        } else {
            foreach ($options as $option) {
                $value = is_array($option) ? ($option['value'] ?? null) : null;
                $label = is_array($option) ? ($option['label'] ?? null) : null;

                if (
                    ! is_array($option) || array_diff(array_keys($option), ['value', 'label']) !== []
                    || ! is_string($value) || preg_match(self::VALUE_PATTERN, $value) !== 1
                    || ! is_string($label) || trim($label) === '' || mb_strlen($label) > 191
                    || isset($normalized[$value])
                ) {
                    $reader->fail('options', 'invalid');
                    break;
                }

                $normalized[$value] = ['value' => $value, 'label' => trim($label)];
            }
        }

        $reader->validate(['options']);

        return ['options' => array_values($normalized)];
    }

    public function validate(mixed $value, array $settings): ?string
    {
        $allowed = Lists::uniqueStrings(is_array($settings['options']) ? array_column($settings['options'], 'value') : []) ?? [];

        if (! $this->multiple) {
            return in_array($value, $allowed, true) ? null : 'invalid';
        }

        $values = Lists::uniqueStrings($value);

        return $values !== null && array_diff($values, $allowed) === [] ? null : 'invalid';
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return $value;
    }

    public function fixedSettings(): array
    {
        return [];
    }

    public function acceptsDefault(): bool
    {
        return true;
    }

    public function validations(): array
    {
        return [];
    }

    public function editors(array $settings): array
    {
        return $this->multiple ? ['checkboxes'] : ['dropdown', 'radios'];
    }

    public function canBeTitle(): bool
    {
        return false;
    }

    public function canBeListColumn(): bool
    {
        return ! $this->multiple;
    }

    public function referencedModels(array $settings): array
    {
        return [];
    }

    public function canReference(ModelKind $kind): bool
    {
        return false;
    }

    public function referencedFields(array $settings): array
    {
        return [];
    }

    public function canReferenceField(string $type): bool
    {
        return false;
    }

    public function fitsForms(array $settings): bool
    {
        return true;
    }
}
