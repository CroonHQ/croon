<?php

declare(strict_types=1);

namespace Croon\Schema\Migrations;

/**
 * What a step of a schema migration does to stored content, as migration
 * files name it.
 */
enum MigrationStepKind: string
{
    /** Rewrites a field's values for another type (`fields.convert` with `type`). */
    case ConvertField = 'convertField';

    /** Moves a field's values between the shared and the translated shape. */
    case TranslateField = 'translateField';

    /** Deletes a model's records, before the model itself is removed. */
    case DeleteModel = 'deleteModel';
}
