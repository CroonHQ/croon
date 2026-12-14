<?php

declare(strict_types=1);

namespace Croon\Schema;

use Croon\Validation\ValidationFailed;
use JsonSerializable;

/**
 * How a field's value may be generated from other fields of its record:
 * the fields it starts from (`fields`, their IDs), the instruction to
 * follow, and the most characters the value should have (`limit`, null
 * for no more than the field allows). The core stores it and checks its
 * shape and references; only a package generates anything with it, such
 * as Pro's AI. Without one, it is never read.
 */
final readonly class Generation implements JsonSerializable
{
    /** The field types whose value can be generated. */
    public const array TYPES = ['text', 'longText', 'seo'];

    /** The longest instruction, in characters. */
    public const int MAX_INSTRUCTION = 1_000;

    /**
     * @param  non-empty-list<string>  $fields  distinct
     */
    public function __construct(
        public array $fields,
        public string $instruction,
        public ?int $limit = null,
    ) {}

    /**
     * Reads a generation from decoded JSON: an object with `fields`, a
     * non-empty list of distinct field IDs, `instruction`, a text, and
     * `limit`, a positive whole number, null or left out for none. Whether
     * the fields exist and the field can be generated is checked with the
     * model (see `Schema::generationProblems()`).
     *
     * @throws ValidationFailed `generation: invalid`, or `generation.<name>` with `required`, `invalid`, `too_long`, or `unknown`
     */
    public static function read(mixed $data): self
    {
        if (! is_array($data) || array_is_list($data)) {
            throw new ValidationFailed(['generation' => 'invalid']);
        }

        $errors = [];
        $fields = $data['fields'] ?? [];
        $instruction = $data['instruction'] ?? '';
        $limit = $data['limit'] ?? null;

        if ($fields === []) {
            $errors['generation.fields'] = 'required';
        } elseif (! self::validFields($fields)) {
            $errors['generation.fields'] = 'invalid';
        }

        if (! is_string($instruction)) {
            $errors['generation.instruction'] = 'invalid';
        } elseif (trim($instruction) === '') {
            $errors['generation.instruction'] = 'required';
        } elseif (mb_strlen(trim($instruction)) > self::MAX_INSTRUCTION) {
            $errors['generation.instruction'] = 'too_long';
        }

        if ($limit !== null && (! is_int($limit) || $limit < 1)) {
            $errors['generation.limit'] = 'invalid';
        }

        foreach (array_keys($data) as $name) {
            if (! in_array($name, ['fields', 'instruction', 'limit'], true)) {
                $errors["generation.{$name}"] = 'unknown';
            }
        }

        if ($errors !== [] || ! is_string($instruction)) {
            throw new ValidationFailed($errors);
        }

        /** @var non-empty-list<string> $fields */
        return new self($fields, trim($instruction), is_int($limit) ? $limit : null);
    }

    /**
     * The same generation without starting from `$fieldId`; null when it
     * has no other field to start from.
     */
    public function without(string $fieldId): ?self
    {
        $fields = array_values(array_filter($this->fields, static fn(string $id): bool => $id !== $fieldId));

        return $fields === [] ? null : new self($fields, $this->instruction, $this->limit);
    }

    /**
     * Canonical form; `limit` only when set.
     *
     * @return array{fields: non-empty-list<string>, instruction: string, limit?: int}
     */
    public function toArray(): array
    {
        return ['fields' => $this->fields, 'instruction' => $this->instruction]
            + ($this->limit === null ? [] : ['limit' => $this->limit]);
    }

    /**
     * @return array{fields: non-empty-list<string>, instruction: string, limit?: int}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    private static function validFields(mixed $fields): bool
    {
        if (! is_array($fields) || ! array_is_list($fields)) {
            return false;
        }

        foreach ($fields as $id) {
            if (! is_string($id) || preg_match(Ids::FIELD_PATTERN, $id) !== 1) {
                return false;
            }
        }

        return count(array_unique($fields)) === count($fields);
    }
}
