<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

/**
 * A field type made for forms alone, such as Pro's file fields, whose
 * values are what a visitor uploaded: a collection, singleton, or block
 * refuses a field of it (`type: unsupported`). A marker: it adds nothing
 * to `FitsForms`. Part of the extension contract (see
 * https://croon.dev/docs/extensions).
 */
interface OnlyInForms extends FitsForms {}
