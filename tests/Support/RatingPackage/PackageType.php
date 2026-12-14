<?php

declare(strict_types=1);

namespace Croon\Tests\Support\RatingPackage;

use Croon\Schema\FieldTypes\DeclaresSiteTypes;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\IndexKind;
use Croon\Schema\FieldTypes\IndexValue;
use Croon\Schema\FieldTypes\SiteTypeNames;
use Croon\Schema\ModelKind;

/**
 * A field type of a package, such as `acme.rating`, that stores what a
 * core type stores under a name of its own, typed for sites as
 * `$siteType` with its own `$declarations`. Tests register it to add a
 * type, and leave it out to see a field whose type is missing.
 */
final readonly class PackageType implements FieldType, DeclaresSiteTypes
{
    /**
     * @param  list<string>  $validations
     * @param  non-empty-list<string>  $editors
     */
    public function __construct(
        private string $name,
        private FieldType $stores,
        private array $validations,
        private array $editors,
        private string $siteType = 'unknown',
        private string $declarations = '',
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function siteType(array $settings, SiteTypeNames $names): string
    {
        return $this->siteType;
    }

    public function siteDeclarations(): string
    {
        return $this->declarations;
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
        return $this->validations;
    }

    public function editors(array $settings): array
    {
        return $this->editors;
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
