<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\IndexKind;
use Croon\Schema\FieldTypes\IndexValue;
use Croon\Schema\FieldTypes\OnlyInForms;
use Croon\Schema\FieldTypes\TextType;
use Croon\Schema\ModelKind;

/**
 * A field type made for forms alone, as Pro's file fields are: it stores
 * the text of the ID of a file the forms package kept, as `test.file`.
 */
final readonly class FormFileType implements FieldType, OnlyInForms
{
    private FieldType $stores;

    public function __construct()
    {
        $this->stores = new TextType();
    }

    public function name(): string
    {
        return 'test.file';
    }

    public function fitsForms(array $settings): bool
    {
        return true;
    }

    public function normalizeSettings(array $settings): array
    {
        return $this->stores->normalizeSettings($settings);
    }

    public function validate(mixed $value, array $settings): ?string
    {
        return $this->stores->validate($value, $settings);
    }

    public function normalizeValue(mixed $value, array $settings): mixed
    {
        return $this->stores->normalizeValue($value, $settings);
    }

    public function fixedSettings(): array
    {
        return [];
    }

    public function acceptsDefault(): bool
    {
        return true;
    }

    public function validations(): array
    {
        return [];
    }

    public function editors(array $settings): array
    {
        return ['input'];
    }

    public function canBeTitle(): bool
    {
        return false;
    }

    public function canBeListColumn(): bool
    {
        return true;
    }

    public function referencedModels(array $settings): array
    {
        return [];
    }

    public function canReference(ModelKind $kind): bool
    {
        return false;
    }

    public function referencedFields(array $settings): array
    {
        return [];
    }

    public function canReferenceField(string $type): bool
    {
        return false;
    }

    public function indexKind(): IndexKind
    {
        return $this->stores->indexKind();
    }

    public function index(mixed $value, array $settings): array
    {
        return $this->stores->index($value, $settings);
    }

    public function indexQuery(string $value, array $settings): ?IndexValue
    {
        return $this->stores->indexQuery($value, $settings);
    }
}
