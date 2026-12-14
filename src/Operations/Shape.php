<?php

declare(strict_types=1);

namespace Croon\Operations;

use LogicException;

/**
 * The shape of one value of an operation's input, written once beside the
 * code that validates it and served as JSON Schema. It tells a client what to send; `parse()` stays the judge of
 * what is accepted.
 */
final readonly class Shape
{
    /**
     * @param  array<string, mixed>  $schema  JSON Schema keywords
     */
    private function __construct(
        private array $schema,
        private bool $required = true,
    ) {}

    public static function string(string $description, ?int $maxLength = null): self
    {
        return new self(['type' => 'string', 'description' => $description] + ($maxLength === null ? [] : ['maxLength' => $maxLength]));
    }

    public static function uuid(string $description): self
    {
        return new self(['type' => 'string', 'format' => 'uuid', 'description' => $description]);
    }

    /**
     * A date and time with its offset, as ISO 8601.
     */
    public static function dateTime(string $description): self
    {
        return new self(['type' => 'string', 'format' => 'date-time', 'description' => $description]);
    }

    /**
     * @param  non-empty-list<string>  $values
     */
    public static function enum(string $description, array $values): self
    {
        return new self(['type' => 'string', 'enum' => $values, 'description' => $description]);
    }

    public static function integer(string $description, ?int $minimum = null, ?int $maximum = null): self
    {
        return new self(
            ['type' => 'integer', 'description' => $description]
            + ($minimum === null ? [] : ['minimum' => $minimum])
            + ($maximum === null ? [] : ['maximum' => $maximum]),
        );
    }

    public static function number(string $description): self
    {
        return new self(['type' => 'number', 'description' => $description]);
    }

    public static function boolean(string $description): self
    {
        return new self(['type' => 'boolean', 'description' => $description]);
    }

    public static function list(string $description, self $items): self
    {
        return new self(['type' => 'array', 'description' => $description, 'items' => $items->toArray()]);
    }

    /**
     * An object with the properties named; those not marked `optional()`
     * are required.
     *
     * @param  array<string, self>  $properties
     */
    public static function object(array $properties, string $description = ''): self
    {
        $required = array_keys(array_filter($properties, static fn(self $property): bool => $property->required));

        return new self(
            ['type' => 'object']
            + ($description === '' ? [] : ['description' => $description])
            // An object, not a list, when there are no properties.
            + ['properties' => (object) array_map(static fn(self $property): array => $property->toArray(), $properties)]
            + ($required === [] ? [] : ['required' => $required]),
        );
    }

    /**
     * An object whose keys are chosen by the client (language codes, field
     * API names), each holding a value of the same shape.
     */
    public static function map(string $description, self $values): self
    {
        return new self(['type' => 'object', 'description' => $description, 'additionalProperties' => $values->toArray()]);
    }

    /**
     * Any JSON value, for input whose shape depends on the project, such
     * as a field's value; the description says where it is defined.
     */
    public static function any(string $description): self
    {
        return new self(['description' => $description]);
    }

    /**
     * The input of an operation that takes none.
     */
    public static function none(): self
    {
        return self::object([]);
    }

    /**
     * May be left out.
     */
    public function optional(): self
    {
        return new self($this->schema, false);
    }

    /**
     * May be sent as `null`.
     */
    public function nullable(): self
    {
        $type = $this->schema['type'] ?? null;

        if (! is_string($type)) {
            throw new LogicException('Only a shape with one type can be made nullable.');
        }

        $schema = $this->schema;
        $schema['type'] = [$type, 'null'];

        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $schema['enum'] = [...$schema['enum'], null];
        }

        return new self($schema, $this->required);
    }

    public function isObject(): bool
    {
        return ($this->schema['type'] ?? null) === 'object';
    }

    /**
     * Names of the properties an object requires.
     *
     * @return list<string>
     */
    public function requiredProperties(): array
    {
        $required = $this->schema['required'] ?? [];

        return is_array($required) ? array_values(array_filter($required, is_string(...))) : [];
    }

    /**
     * @return array<string, mixed> JSON Schema
     */
    public function toArray(): array
    {
        return $this->schema;
    }
}
