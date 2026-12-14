<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Support\Lists;
use Croon\Validation\ValidationFailed;

/**
 * Reads field type settings and collects every problem, keyed by setting.
 */
final class Settings
{
    /** @var array<string, string> */
    private array $errors = [];

    /**
     * @param  array<mixed>  $values
     */
    public function __construct(private readonly array $values) {}

    public function bool(string $key, bool $default): bool
    {
        $value = $this->values[$key] ?? $default;

        if (! is_bool($value)) {
            $this->errors[$key] = 'invalid';

            return $default;
        }

        return $value;
    }

    /**
     * One of `$allowed`; `$default` when the setting is missing.
     *
     * @template T of string
     *
     * @param  non-empty-list<T>  $allowed
     * @param  T  $default
     * @return T
     */
    public function choice(string $key, array $allowed, string $default): string
    {
        $value = $this->values[$key] ?? $default;

        if (! in_array($value, $allowed, true)) {
            $this->errors[$key] = 'invalid';

            return $default;
        }

        return $value;
    }

    /**
     * Distinct items of `$allowed`, possibly none, returned in the order of
     * `$allowed`; `$default` when the setting is missing.
     *
     * @param  list<string>  $allowed
     * @param  list<string>  $default
     * @return list<string>
     */
    public function subset(string $key, array $allowed, array $default): array
    {
        $value = $this->values[$key] ?? $default;
        $strings = Lists::uniqueStrings($value);

        if ($strings === null || array_diff($strings, $allowed) !== []) {
            $this->errors[$key] = 'invalid';

            return $default;
        }

        return array_values(array_intersect($allowed, $strings));
    }

    /**
     * An optional string matching `$pattern`; null when it is missing.
     */
    public function optionalString(string $key, string $pattern): ?string
    {
        $value = $this->values[$key] ?? null;

        if ($value !== null && (! is_string($value) || preg_match($pattern, $value) !== 1)) {
            $this->errors[$key] = 'invalid';

            return null;
        }

        return $value;
    }

    /**
     * A non-empty list of strings without duplicates, each matching `$pattern`.
     *
     * @return list<string>
     */
    public function stringList(string $key, string $pattern): array
    {
        $value = $this->values[$key] ?? null;
        $strings = Lists::uniqueStrings($value) ?? [];

        if (
            $strings === []
            || array_filter($strings, static fn(string $item): bool => preg_match($pattern, $item) !== 1) !== []
        ) {
            $this->errors[$key] = $value === null ? 'required' : 'invalid';

            return [];
        }

        return $strings;
    }

    public function fail(string $key, string $code): void
    {
        $this->errors[$key] = $code;
    }

    /**
     * Unknown settings are refused, so typos never pass silently.
     *
     * @param  list<string>  $known
     *
     * @throws ValidationFailed
     */
    public function validate(array $known): void
    {
        foreach (array_keys($this->values) as $key) {
            if (! in_array($key, $known, true)) {
                $this->errors[(string) $key] = 'unknown';
            }
        }

        if ($this->errors !== []) {
            throw new ValidationFailed($this->errors);
        }
    }
}
