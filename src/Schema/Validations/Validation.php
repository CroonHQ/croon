<?php

declare(strict_types=1);

namespace Croon\Schema\Validations;

use Croon\Schema\FieldTypes\FieldType;

/**
 * A rule a field's values must follow on top of its type, such as a length
 * or a pattern. Field types declare which rules they support by name.
 */
interface Validation
{
    /**
     * Name used in schema files, such as `length`.
     */
    public function name(): string;

    /**
     * Checks the rule's configuration and returns it in canonical form, or
     * null when the configuration turns the rule off.
     *
     * @param  array<string, mixed>  $settings  normalized settings of the field
     *
     * @throws \Croon\Validation\ValidationFailed keyed by path below `validations`, such as `length.max`
     */
    public function normalize(mixed $config, FieldType $type, array $settings): mixed;

    /**
     * Error code for a value of the field's type that breaks the rule, or null
     * when it follows it. Rules that compare records with each other, such as
     * `unique`, are checked by the content layer and accept every value here.
     *
     * @param  mixed  $config  normalized configuration
     */
    public function check(mixed $value, mixed $config): ?string;
}
