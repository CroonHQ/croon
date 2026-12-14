<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * When a field, or a group of a model's layout, shows in the record
 * editor: while another field of the same model or block (`field`, its
 * ID) holds one of `values`. The core stores and keeps it; what it means
 * is up to the interpreter a package registers (see
 * `Croon\Extension\FieldConditions`). Without one, it is never read, and
 * every field shows.
 */
final readonly class Condition implements JsonSerializable
{
    /**
     * @param  non-empty-list<string|bool>  $values  distinct
     */
    public function __construct(
        public string $field,
        public array $values,
    ) {}

    /**
     * Reads a condition from decoded JSON: an object with exactly `field`
     * and `values`, a non-empty list of distinct texts or booleans. Whether
     * `field` names another field of the model is checked with the model
     * (see `Schema::conditionProblems()`).
     *
     * @param  string  $key  the JSON path of the condition, which errors start with
     *
     * @throws ValidationFailed `{$key}: invalid`, `{$key}.field: invalid`, `{$key}.values: invalid`, or `{$key}.<name>: unknown`
     */
    public static function read(mixed $data, string $key = 'condition'): self
    {
        if (! is_array($data) || array_is_list($data) || ! array_key_exists('field', $data) || ! array_key_exists('values', $data)) {
            throw new ValidationFailed([$key => 'invalid']);
        }

        $errors = [];
        $field = $data['field'];
        $values = $data['values'];

        if (! is_string($field) || preg_match(Ids::FIELD_PATTERN, $field) !== 1) {
            $errors["{$key}.field"] = 'invalid';
        }

        if (! self::validValues($values)) {
            $errors["{$key}.values"] = 'invalid';
        }

        foreach (array_keys($data) as $name) {
            if (! in_array($name, ['field', 'values'], true)) {
                $errors["{$key}.{$name}"] = 'unknown';
            }
        }

        if ($errors !== [] || ! is_string($field) || ! is_array($values) || $values === [] || ! array_is_list($values)) {
            throw new ValidationFailed($errors);
        }

        /** @var non-empty-list<string|bool> $values */
        return new self($field, $values);
    }

    /**
     * @return array{field: string, values: non-empty-list<string|bool>}
     */
    public function toArray(): array
    {
        return ['field' => $this->field, 'values' => $this->values];
    }

    /**
     * @return array{field: string, values: non-empty-list<string|bool>}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function validValues(mixed $values): bool
    {
        if (! is_array($values) || $values === [] || ! array_is_list($values)) {
            return false;
        }

        $seen = [];

        foreach ($values as $value) {
            if ((! is_string($value) && ! is_bool($value)) || in_array($value, $seen, true)) {
                return false;
            }

            $seen[] = $value;
        }

        return true;
    }
}
