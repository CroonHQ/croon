<?php

declare(strict_types=1);

namespace Croon\Schema\Validations;

use Croon\Schema\FieldTypes\FieldType;
use Croon\Validation\ValidationFailed;

/**
 * A yes or no that must be yes, such as a form's "I accept the privacy
 * policy": a yes or no is never required, since no is an answer, so this
 * is how a form insists on yes. Only forms take it (see
 * `Schema::kindProblems()`). Its `description` is the message a site shows
 * a visitor who leaves it unticked.
 */
final readonly class Accepted implements Validation
{
    public const int MAXIMUM_DESCRIPTION_LENGTH = Pattern::MAXIMUM_DESCRIPTION_LENGTH;

    public function name(): string
    {
        return 'accepted';
    }

    /**
     * @return array{description: string}
     */
    public function normalize(mixed $config, FieldType $type, array $settings): array
    {
        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            throw new ValidationFailed(['accepted' => 'invalid']);
        }

        $errors = [];
        $description = $config['description'] ?? '';

        if (! is_string($description)) {
            $errors['accepted.description'] = 'invalid';
        } elseif (mb_strlen(trim($description)) > self::MAXIMUM_DESCRIPTION_LENGTH) {
            $errors['accepted.description'] = 'too_long';
        }

        foreach (array_keys($config) as $key) {
            if ($key !== 'description') {
                $errors["accepted.{$key}"] = 'unknown';
            }
        }

        if ($errors !== [] || ! is_string($description)) {
            throw new ValidationFailed($errors);
        }

        return ['description' => trim($description)];
    }

    public function check(mixed $value, mixed $config): ?string
    {
        return $value === true ? null : 'accepted';
    }
}
