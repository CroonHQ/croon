<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Content\RecordWriteRules;
use Croon\Database\Migration;
use Croon\Http\Routes;
use Croon\Operations\Operation;
use Croon\Schema\Conversions\Converter;
use Croon\Schema\Conversions\Converters;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\ModelKind;
use Croon\Schema\Validations\Validation;
use Croon\Schema\Validations\Validations;
use LogicException;

/**
 * The registry packages fill while they register, kept apart from the
 * catalogs it becomes so that nothing can be added once they are read.
 */
final class Registrations implements Registry
{
    /**
     * Where panel code may be: the folders the web server serves it from
     * (`.htaccess`), a path of plain names that never climbs out of them.
     */
    private const string PANEL_MODULE = '#^(pro|extensions/[a-z][a-z0-9]*)/panel/([A-Za-z0-9_-][A-Za-z0-9._-]*/)*[A-Za-z0-9_-][A-Za-z0-9._-]*\.js$#D';

    /** @var list<FieldType> */
    private array $fieldTypes = [];

    /**
     * The package each field type comes from, by type name; the core's
     * are not listed.
     *
     * @var array<string, string>
     */
    private array $origins = [];

    /** The package registering now, or null for the core. */
    private ?string $origin = null;

    /** @var list<Operation> */
    private array $operations = [];

    /** @var list<Converter> */
    private array $converters = [];

    /** @var list<Validation> */
    private array $validations = [];

    /** @var array<string, Migration> */
    private array $migrations = [];

    /** @var list<RecordWriteRule> */
    private array $recordWriteRules = [];

    /** @var list<RecordWriteGuard> */
    private array $recordWriteGuards = [];

    /** @var list<RoleLanguages> */
    private array $roleLanguages = [];

    /** @var list<string> */
    private array $panelModules = [];

    private ?FieldConditions $fieldConditions = null;

    /** @var list<ModelKind> */
    private array $modelKinds = [];

    /** @var list<TeamAccess> */
    private array $teamAccess = [];

    /** @var array<string, PublicEndpoint> */
    private array $publicEndpoints = [];

    /** @var list<RecordWatcher> */
    private array $recordWatchers = [];

    /** @var list<Housekeeping> */
    private array $housekeeping = [];

    /**
     * Lets `$extension` register, recording `$origin` (`pro`, an
     * extension's name, or null for the core) as where its field types
     * come from.
     *
     * @throws LogicException when `$origin` is no package's name
     */
    public function register(Extension $extension, ?string $origin): void
    {
        if ($origin !== null && preg_match(ScopedRegistry::NAME, $origin) !== 1) {
            throw new LogicException(sprintf('"%s" is not the name of a package.', $origin));
        }

        $this->origin = $origin;

        try {
            $extension->register($this);
        } finally {
            $this->origin = null;
        }
    }

    public function addFieldType(FieldType $type): void
    {
        $this->fieldTypes[] = $type;

        if ($this->origin !== null) {
            $this->origins[$type->name()] ??= $this->origin;
        }
    }

    public function addOperation(Operation $operation): void
    {
        if (preg_match('#^' . Routes::OPERATION_NAME . '$#D', $operation->name()) !== 1) {
            throw new LogicException(sprintf('Operation "%s" has a name the admin API cannot reach.', $operation->name()));
        }

        $this->operations[] = $operation;
    }

    public function addConversion(Converter $converter): void
    {
        $this->converters[] = $converter;
    }

    public function addValidation(Validation $validation): void
    {
        $this->validations[] = $validation;
    }

    public function addMigration(Migration $migration): void
    {
        if (isset($this->migrations[$migration->id()])) {
            throw new LogicException(sprintf('Migration "%s" is registered twice.', $migration->id()));
        }

        // Backups know a package's tables by the name its migrations carry.
        if ($this->origin !== null && ! str_starts_with($migration->id(), $this->origin . '.')) {
            throw new LogicException(sprintf('Migration "%s" does not start with "%s.".', $migration->id(), $this->origin));
        }

        $this->migrations[$migration->id()] = $migration;
    }

    public function addRecordWriteRule(RecordWriteRule $rule): void
    {
        $this->recordWriteRules[] = $rule;
    }

    public function addRecordWriteGuard(RecordWriteGuard $guard): void
    {
        $this->recordWriteGuards[] = $guard;
    }

    public function addRoleLanguages(RoleLanguages $languages): void
    {
        $this->roleLanguages[] = $languages;
    }

    public function setFieldConditions(FieldConditions $conditions): void
    {
        if ($this->fieldConditions !== null) {
            throw new LogicException('Field conditions are registered twice.');
        }

        $this->fieldConditions = $conditions;
    }

    public function addPanelModule(string $path): void
    {
        if (preg_match(self::PANEL_MODULE, $path) !== 1) {
            throw new LogicException(sprintf('Panel module "%s" is not a .js file under pro/panel/ or extensions/<name>/panel/.', $path));
        }

        if (in_array($path, $this->panelModules, true)) {
            throw new LogicException(sprintf('Panel module "%s" is registered twice.', $path));
        }

        $this->panelModules[] = $path;
    }

    public function enableTeam(TeamAccess $access): void
    {
        $this->teamAccess[] = $access;
    }

    public function enableModelKind(ModelKind $kind): void
    {
        if (! in_array($kind, $this->modelKinds, true)) {
            $this->modelKinds[] = $kind;
        }
    }

    public function addPublicEndpoint(string $name, PublicEndpoint $endpoint): void
    {
        if (preg_match('#^' . Routes::PUBLIC_ENDPOINT_NAME . '$#D', $name) !== 1 || in_array($name, Routes::reservedApiNames(), true)) {
            throw new LogicException(sprintf('Public endpoint "%s" is not lowercase words joined by hyphens, or is one of the core\'s.', $name));
        }

        if (isset($this->publicEndpoints[$name])) {
            throw new LogicException(sprintf('Public endpoint "%s" is registered twice.', $name));
        }

        $this->publicEndpoints[$name] = $endpoint;
    }

    public function addRecordWatcher(RecordWatcher $watcher): void
    {
        $this->recordWatchers[] = $watcher;
    }

    public function addHousekeeping(Housekeeping $task): void
    {
        $this->housekeeping[] = $task;
    }

    /**
     * The catalogs of what was registered; a name registered twice throws
     * here, as each catalog is built.
     */
    public function catalogs(): Catalogs
    {
        return new Catalogs(
            new FieldTypes($this->fieldTypes, new Validations($this->validations), $this->origins, $this->fieldConditions),
            new Converters($this->converters),
            $this->operations,
            array_values($this->migrations),
            new RecordWriteRules($this->recordWriteRules, $this->recordWriteGuards),
            $this->roleLanguages,
            $this->teamAccess,
            $this->panelModules,
            [...ModelKind::core(), ...array_values(array_filter($this->modelKinds, static fn(ModelKind $kind): bool => ! in_array($kind, ModelKind::core(), true)))],
            $this->publicEndpoints,
            $this->recordWatchers,
            $this->housekeeping,
        );
    }
}
