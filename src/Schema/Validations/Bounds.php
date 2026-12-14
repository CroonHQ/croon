<?php

declare(strict_types=1);

namespace Croon\Schema\Validations;

use Croon\Validation\ValidationFailed;

/**
 * Reads `{min, max}` limits shared by `length` and `range`: both optional,
 * at least one, and `min` not above `max`.
 */
final class Bounds
{
    /**
     * @param  callable(mixed): bool  $accepts  whether a limit is a valid value
     * @return array{min?: int|float, max?: int|float}
     *
     * @throws ValidationFailed keyed by `$name` or `$name.min` and `$name.max`
     */
    public static function read(mixed $config, string $name, callable $accepts): array
    {
        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            throw new ValidationFailed([$name => 'invalid']);
        }

        $errors = [];
        $bounds = [];

        foreach (['min', 'max'] as $key) {
            if (! array_key_exists($key, $config)) {
                continue;
            }

            if (! $accepts($config[$key]) || (! is_int($config[$key]) && ! is_float($config[$key]))) {
                $errors["{$name}.{$key}"] = 'invalid';
            } else {
                $bounds[$key] = $config[$key];
            }
        }

        foreach (array_keys($config) as $key) {
            if (! in_array($key, ['min', 'max'], true)) {
                $errors["{$name}.{$key}"] = 'unknown';
            }
        }

        if ($errors === [] && $bounds === []) {
            $errors[$name] = 'required';
        }

        if (isset($bounds['min'], $bounds['max']) && $bounds['min'] > $bounds['max']) {
            $errors["{$name}.max"] = 'invalid';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $bounds;
    }
}
