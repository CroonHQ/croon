<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Content\RecordWriteRules;
use Croon\Database\Migration;
use Croon\Operations\Operation;
use Croon\Schema\Conversions\Converters;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\ModelKind;

/**
 * What an installation offers, as the core and the packages it loads
 * registered it: the catalogs the rest of Croon reads instead of fixed
 * lists, so a package adds to them the way the core does.
 */
final readonly class Catalogs
{
    /**
     * @param  list<Operation>  $operations  those of packages; the core's are built with the services they need
     * @param  list<Migration>  $migrations
     * @param  list<RoleLanguages>  $roleLanguages
     * @param  list<TeamAccess>  $teamAccess
     * @param  list<string>  $panelModules  paths from the installation's folder
     * @param  non-empty-list<ModelKind>  $modelKinds  the kinds `models.create` makes, the core's first
     * @param  array<string, PublicEndpoint>  $publicEndpoints  by name
     * @param  list<RecordWatcher>  $recordWatchers  those of packages
     * @param  list<Housekeeping>  $housekeeping  that of packages
     */
    public function __construct(
        private FieldTypes $fieldTypes,
        private Converters $converters,
        private array $operations,
        private array $migrations,
        private RecordWriteRules $recordWriteRules,
        private array $roleLanguages,
        private array $teamAccess,
        private array $panelModules,
        private array $modelKinds,
        private array $publicEndpoints,
        private array $recordWatchers,
        private array $housekeeping,
    ) {}

    /**
     * The catalogs of what the core and then `$packages` register, in
     * that order, each field type marked with the package it comes from.
     */
    public static function of(Extension $core, LoadedPackage ...$packages): self
    {
        $registrations = new Registrations();
        $registrations->register($core, null);

        foreach ($packages as $package) {
            $registrations->register($package->extension, $package->origin);
        }

        return $registrations->catalogs();
    }

    /**
     * Field types with the validations they may have, and the package
     * each one comes from.
     */
    public function fieldTypes(): FieldTypes
    {
        return $this->fieldTypes;
    }

    public function converters(): Converters
    {
        return $this->converters;
    }

    /**
     * @return list<Operation>
     */
    public function operations(): array
    {
        return $this->operations;
    }

    /**
     * @return list<Migration>
     */
    public function migrations(): array
    {
        return $this->migrations;
    }

    public function recordWriteRules(): RecordWriteRules
    {
        return $this->recordWriteRules;
    }

    /**
     * The checks of a new list of languages for a custom role; none
     * without Pro, so that such a list is refused.
     *
     * @return list<RoleLanguages>
     */
    public function roleLanguages(): array
    {
        return $this->roleLanguages;
    }

    /**
     * What lets several people sign in; none without Pro, so that only
     * one person does.
     *
     * @return list<TeamAccess>
     */
    public function teamAccess(): array
    {
        return $this->teamAccess;
    }

    /**
     * The panel code to import when the panel starts, in the order it
     * registered, by its path from the installation's folder.
     *
     * @return list<string>
     */
    public function panelModules(): array
    {
        return $this->panelModules;
    }

    /**
     * The kinds of model `models.create` makes: the core's, and those a
     * package enabled (Pro's `form`).
     *
     * @return non-empty-list<ModelKind>
     */
    public function modelKinds(): array
    {
        return $this->modelKinds;
    }

    /**
     * The public endpoints of packages, by name (`/api/{name}`).
     *
     * @return array<string, PublicEndpoint>
     */
    public function publicEndpoints(): array
    {
        return $this->publicEndpoints;
    }

    /**
     * What packages want told of every write to a record.
     *
     * @return list<RecordWatcher>
     */
    public function recordWatchers(): array
    {
        return $this->recordWatchers;
    }

    /**
     * What packages want done each time the scheduler checks.
     *
     * @return list<Housekeeping>
     */
    public function housekeeping(): array
    {
        return $this->housekeeping;
    }
}
