<?php

declare(strict_types=1);

namespace Croon\Schema\Validations;

use Croon\Schema\FieldTypes\FieldType;
use Croon\Validation\ValidationFailed;

/**
 * Text that matches a regular expression (`regex`, PCRE in Unicode mode,
 * without delimiters), with a `description` editors read when a value does
 * not match, such as "Lowercase letters and hyphens".
 */
final readonly class Pattern implements Validation
{
    public const int MAXIMUM_REGEX_LENGTH = 500;

    public const int MAXIMUM_DESCRIPTION_LENGTH = 200;

    public function name(): string
    {
        return 'pattern';
    }

    /**
     * @return array{regex: string, description: string}
     */
    public function normalize(mixed $config, FieldType $type, array $settings): array
    {
        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            throw new ValidationFailed(['pattern' => 'invalid']);
        }

        $errors = [];
        $regex = $config['regex'] ?? '';
        $description = $config['description'] ?? '';

        if (! is_string($regex)) {
            $errors['pattern.regex'] = 'invalid';
        } elseif ($regex === '') {
            $errors['pattern.regex'] = 'required';
        } elseif (mb_strlen($regex) > self::MAXIMUM_REGEX_LENGTH) {
            $errors['pattern.regex'] = 'too_long';
        } elseif (! self::compiles($regex)) {
            $errors['pattern.regex'] = 'invalid';
        }

        if (! is_string($description)) {
            $errors['pattern.description'] = 'invalid';
        } elseif (mb_strlen(trim($description)) > self::MAXIMUM_DESCRIPTION_LENGTH) {
            $errors['pattern.description'] = 'too_long';
        }

        foreach (array_keys($config) as $key) {
            if (! in_array($key, ['regex', 'description'], true)) {
                $errors["pattern.{$key}"] = 'unknown';
            }
        }

        if ($errors !== [] || ! is_string($regex) || ! is_string($description)) {
            throw new ValidationFailed($errors);
        }

        return ['regex' => $regex, 'description' => trim($description)];
    }

    /**
     * A value matches when the expression finds it; anchor the expression
     * (`^…$`) to match whole values. An expression that fails while matching,
     * such as one that backtracks too much, counts as a mismatch.
     */
    public function check(mixed $value, mixed $config): ?string
    {
        if (! is_string($value) || ! is_array($config) || ! is_string($config['regex'] ?? null)) {
            return null;
        }

        return preg_match(self::delimited($config['regex']), $value) === 1 ? null : 'pattern';
    }

    /**
     * The expression with delimiters, the Unicode flag, and `D`, so `$`
     * never matches before a final line break. Slashes that are not already
     * escaped get a backslash, so any expression fits between the delimiters.
     */
    public static function delimited(string $regex): string
    {
        return '/' . preg_replace('~(?<!\\\\)((?:\\\\\\\\)*)/~', '$1\\/', $regex) . '/uD';
    }

    private static function compiles(string $regex): bool
    {
        // An invalid expression raises a warning besides returning false.
        set_error_handler(static fn(): bool => true);

        try {
            return preg_match(self::delimited($regex), '') !== false;
        } finally {
            restore_error_handler();
        }
    }
}
