<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Schema\ModelKind;

/**
 * A kind of field: what settings it accepts, which values are valid, which
 * validations and editors it offers, and how its values are indexed.
 * The core and packages add field types by implementing this interface and
 * registering them through `Croon\Extension\Registry`; the core never
 * switches on type names. Part of the extension contract.
 */
interface FieldType
{
    /**
     * Stable name stored in schema files, such as `text` or `relation`.
     */
    public function name(): string;

    /**
     * Checks the field's settings and returns them complete, with defaults
     * filled in and in canonical key order.
     *
     * @param  array<mixed>  $settings
     * @return array<string, mixed>
     *
     * @throws \Croon\Validation\ValidationFailed keyed by setting name
     */
    public function normalizeSettings(array $settings): array;

    /**
     * Error code for a value that does not fit the field, or null when it
     * fits. `null` (no value) is checked by the caller, not here.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     */
    public function validate(mixed $value, array $settings): ?string;

    /**
     * A valid value as it is stored: the same value, or a cleaned one (HTML
     * sanitized, a colour in lowercase). Null means nothing is left to store,
     * such as an HTML document without content, and counts as no value.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     */
    public function normalizeValue(mixed $value, array $settings): mixed;

    /**
     * Settings that cannot change once the field exists, because they change
     * what stored values mean, such as the format of a long text. Changing
     * them needs a conversion.
     *
     * @return list<string>
     */
    public function fixedSettings(): array;

    /**
     * Whether the field may have a default value for new records.
     */
    public function acceptsDefault(): bool;

    /**
     * Names of the validations the field may have, such as `unique` or
     * `length` (see `Croon\Schema\Validations\Validations`).
     *
     * @return list<string>
     */
    public function validations(): array;

    /**
     * Names of the controls the record editor may show for the field, such as
     * `switch` or `checkbox`; the first one is the default. They may depend on
     * the settings, as the format of a long text does.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     * @return non-empty-list<string>
     */
    public function editors(array $settings): array;

    /**
     * Whether the field's value can name a record in lists and the editor.
     */
    public function canBeTitle(): bool;

    /**
     * Whether the field's value is short enough to show as a column of the
     * record list (a model's `listColumns`); relations qualify by showing
     * the titles of the records they link to.
     */
    public function canBeListColumn(): bool;

    /**
     * IDs of the models the field refers to, read from its settings: the
     * targets of a relation, the blocks a block field allows. The schema
     * checks they exist and keeps them from being deleted.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     * @return list<string>
     */
    public function referencedModels(array $settings): array;

    /**
     * Whether the field may refer to a model of this kind.
     */
    public function canReference(ModelKind $kind): bool;

    /**
     * IDs of other fields of the same model the settings refer to, keyed by
     * setting name, such as the text field a slug is made from. The schema
     * checks each exists and has a type the field accepts
     * (`canReferenceField`); deleting that field removes the setting, so
     * such settings are always optional.
     *
     * @param  array<string, mixed>  $settings  normalized settings
     * @return array<string, string>
     */
    public function referencedFields(array $settings): array;

    /**
     * Whether a setting of the field may refer to a field of type `$type`.
     */
    public function canReferenceField(string $type): bool;

    /**
     * Which index column the type fills; `None` means its values cannot be
     * filtered or sorted.
     */
    public function indexKind(): IndexKind;

    /**
     * What the content index stores for a valid value, so records can be
     * filtered and sorted by it: one entry, one per item of a list, or none
     * for values not worth indexing (long text).
     *
     * @param  array<string, mixed>  $settings
     * @return list<IndexValue>
     */
    public function index(mixed $value, array $settings): array;

    /**
     * A filter value from a URL (always text) as the index stores it, or
     * null when it can never match, such as `abc` for a number.
     *
     * @param  array<string, mixed>  $settings
     */
    public function indexQuery(string $value, array $settings): ?IndexValue;
}
