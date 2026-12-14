<?php

declare(strict_types=1);

namespace Croon\Validation;

use BackedEnum;

/**
 * Reads typed values from decoded JSON input and collects every problem, so a
 * client sees all invalid fields at once. Error codes are stable and
 * translated by clients: `required`, `invalid`, `too_long`.
 */
final class Input
{
    /** @var array<string, string> */
    private array $errors = [];

    /**
     * @param  array<mixed>  $values
     */
    public function __construct(private readonly array $values) {}

    /**
     * Trimmed, non-empty text of at most `$maxLength` characters.
     */
    public function text(string $key, int $maxLength = 191): string
    {
        $value = $this->values[$key] ?? null;
        $text = is_string($value) ? trim($value) : '';

        if ($text === '') {
            $this->errors[$key] = 'required';
        } elseif (mb_strlen($text) > $maxLength) {
            $this->errors[$key] = 'too_long';
        }

        return $text;
    }

    /**
     * A trimmed email address, in lower case so it compares as it is
     * stored, of at most 191 characters.
     */
    public function email(string $key): string
    {
        $email = mb_strtolower($this->text($key));

        if (! isset($this->errors[$key]) && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->errors[$key] = 'invalid';
        }

        return $email;
    }

    /**
     * Trimmed text of at most `$maxLength` characters that may be left out
     * or empty, read as `''`.
     */
    public function optionalText(string $key, int $maxLength = 191): string
    {
        $value = $this->values[$key] ?? '';

        if (! is_string($value)) {
            $this->errors[$key] = 'invalid';

            return '';
        }

        if (mb_strlen(trim($value)) > $maxLength) {
            $this->errors[$key] = 'too_long';
        }

        return trim($value);
    }

    /**
     * Trimmed, non-empty text that matches `$pattern`, such as an
     * identifier.
     */
    public function matching(string $key, string $pattern): string
    {
        $text = $this->text($key);

        if (! isset($this->errors[$key]) && preg_match($pattern, $text) !== 1) {
            $this->errors[$key] = 'invalid';
        }

        return $text;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->values[$key] ?? $default;

        if (! is_bool($value)) {
            $this->errors[$key] = 'invalid';

            return $default;
        }

        return $value;
    }

    public function int(string $key, int $default, int $min, int $max): int
    {
        $value = $this->values[$key] ?? $default;

        if (! is_int($value) || $value < $min || $value > $max) {
            $this->errors[$key] = 'invalid';

            return $default;
        }

        return $value;
    }

    /**
     * @template T of BackedEnum
     *
     * @param  class-string<T>  $enum
     * @return T|null
     */
    public function enum(string $key, string $enum): ?BackedEnum
    {
        $value = $this->values[$key] ?? null;
        $case = is_string($value) || is_int($value) ? $enum::tryFrom($value) : null;

        if ($case === null) {
            $this->errors[$key] = $value === null ? 'required' : 'invalid';
        }

        return $case;
    }

    /**
     * An identifier in the canonical lowercase UUID form, or null when absent
     * and not required.
     */
    public function uuid(string $key, bool $required = true): ?string
    {
        $value = $this->values[$key] ?? null;

        if ($value === null && ! $required) {
            return null;
        }

        if (! is_string($value) || preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $value) !== 1) {
            $this->errors[$key] = $value === null ? 'required' : 'invalid';

            return null;
        }

        return $value;
    }

    /**
     * @throws ValidationFailed when any value read so far is invalid
     */
    public function validate(): void
    {
        if ($this->errors !== []) {
            throw new ValidationFailed($this->errors);
        }
    }
}
