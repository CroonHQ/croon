<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Schema\Model;

/**
 * The one way a form's records are created: what a site's visitor sends.
 * Values are keyed by API name and checked exactly as `records.create`
 * checks an editor's (types, validations, required fields, uniqueness,
 * and what conditions hide), so a site gets the same errors the panel
 * shows. Part of the extension contract (see https://croon.dev/docs/extensions).
 */
interface PublicRecords
{
    /**
     * Creates a record of the form `$form` with `$values`, by the system
     * actor (no person), telling record observers, so the webhooks that
     * ask for `record.created` are called. Returns its ID. A key that
     * names no field is refused as `unknown`.
     *
     * @param  array<mixed>  $values  by API name
     *
     * @throws SubmissionRefused with the errors, keyed by API name
     */
    public function submit(Model $form, array $values): string;

    /**
     * The errors `submit()` would refuse `$values` with, without writing
     * anything, keyed by API name; empty when they are valid.
     *
     * @param  array<mixed>  $values  by API name
     * @return array<string, string>
     */
    public function validate(Model $form, array $values): array;
}
