<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type a form may have: something a site's visitor can fill in,
 * such as a text, a choice, or an email address. A form refuses fields of
 * any other type (`type: unsupported`), so a type that does not implement
 * it never reaches a form. Part of the extension contract (see
 * https://croon.dev/docs/extensions).
 */
interface FitsForms
{
    /**
     * Whether a field with these settings fits a form, for a type that
     * fits only with some of them (a long text only when plain); a form
     * refuses the others with `settings: unsupported`.
     *
     * @param  array<string, mixed>  $settings
     */
    public function fitsForms(array $settings): bool;
}
