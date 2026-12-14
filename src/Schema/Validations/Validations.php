<?php

declare(strict_types=1);

namespace Croon\Schema\Validations;

use Croon\Schema\FieldTypes\FieldType;
use Croon\Validation\ValidationFailed;
use LogicException;

/**
 * Catalog of the validations a field may have, in the canonical order of
 * schema files: the order they were registered in. Each field type says
 * which ones it supports.
 */
final readonly class Validations
{
    /** @var array<string, Validation> */
    private array $validations;

    /**
     * @param  list<Validation>  $validations
     */
    public function __construct(array $validations)
    {
        $byName = [];

        foreach ($validations as $validation) {
            if (isset($byName[$validation->name()])) {
                throw new LogicException(sprintf('Validation "%s" is registered twice.', $validation->name()));
            }

            $byName[$validation->name()] = $validation;
        }

        $this->validations = $byName;
    }

    /**
     * The validations Croon ships with.
     */
    public static function core(): self
    {
        return new self([new Unique(), new Length(), new Range(), new Pattern(), new AllowedValues(), new Accepted()]);
    }

    /**
     * @return list<Validation>
     */
    public function all(): array
    {
        return array_values($this->validations);
    }

    public function find(string $name): ?Validation
    {
        return $this->validations[$name] ?? null;
    }

    /**
     * Checks the validations of a field of `$type` and returns those that are
     * on, normalized and in canonical order.
     *
     * @param  array<string, mixed>  $settings  normalized settings of the field
     * @return array<string, mixed>
     *
     * @throws ValidationFailed keyed by JSON path, such as `validations.length.max`
     */
    public function normalize(mixed $input, FieldType $type, array $settings): array
    {
        if (! is_array($input) || ($input !== [] && array_is_list($input))) {
            throw new ValidationFailed(['validations' => 'invalid']);
        }

        $errors = [];

        foreach (array_keys($input) as $name) {
            if (! isset($this->validations[$name])) {
                $errors["validations.{$name}"] = 'unknown';
            } elseif (! in_array($name, $type->validations(), true)) {
                $errors["validations.{$name}"] = 'unsupported';
            }
        }

        $normalized = [];

        foreach ($this->validations as $name => $validation) {
            if (! array_key_exists($name, $input) || isset($errors["validations.{$name}"])) {
                continue;
            }

            try {
                $config = $validation->normalize($input[$name], $type, $settings);

                if ($config !== null) {
                    $normalized[$name] = $config;
                }
            } catch (ValidationFailed $exception) {
                foreach ($exception->errors as $key => $code) {
                    $errors["validations.{$key}"] = $code;
                }
            }
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $normalized;
    }

    /**
     * The validations a draft that may still be incomplete follows: all but
     * the minimum of `length`, which only finished content needs. Maximums,
     * ranges, patterns, and allowed values still apply, so no stored value
     * is ever malformed.
     *
     * @param  array<string, mixed>  $validations  normalized validations of the field
     * @return array<string, mixed>
     */
    public static function forIncomplete(array $validations): array
    {
        $length = $validations['length'] ?? null;

        if (! is_array($length) || ! array_key_exists('min', $length)) {
            return $validations;
        }

        unset($length['min']);

        if ($length === []) {
            unset($validations['length']);
        } else {
            $validations['length'] = $length;
        }

        return $validations;
    }

    /**
     * The first rule a value of the field's type breaks, as an error code, or
     * null when it follows all of them.
     *
     * @param  array<string, mixed>  $validations  normalized validations of the field
     */
    public function check(mixed $value, array $validations): ?string
    {
        foreach ($validations as $name => $config) {
            $error = $this->find($name)?->check($value, $config);

            if ($error !== null) {
                return $error;
            }
        }

        return null;
    }
}
