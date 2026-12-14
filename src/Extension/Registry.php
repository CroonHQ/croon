<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Database\Migration;
use Croon\Operations\Operation;
use Croon\Schema\Conversions\Converter;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\ModelKind;
use Croon\Schema\Validations\Validation;

/**
 * What a package adds to Croon through its `Extension::register()`. The
 * core registers first, so a package cannot replace what the core offers:
 * a field type, validation, operation, or migration whose name is
 * already registered stops the request. Part of the extension
 * contract (see https://croon.dev/docs/extensions).
 */
interface Registry
{
    /**
     * A kind of field. Its optional capabilities are the interfaces it
     * implements, such as `ReferencesRecords` or `MakesSamples`.
     */
    public function addFieldType(FieldType $type): void;

    /**
     * An action of the admin API, run by the engine with one of the
     * existing permissions, for the panel and for agents.
     */
    public function addOperation(Operation $operation): void;

    /**
     * A conversion between field types, offered after those registered
     * before it.
     */
    public function addConversion(Converter $converter): void;

    /**
     * A validation the field types that name it may have.
     */
    public function addValidation(Validation $validation): void;

    /**
     * A change to the package's own tables; its ID starts with the
     * package's name, so it never collides with another package's.
     */
    public function addMigration(Migration $migration): void;

    /**
     * A rule every change to a record's values and languages must pass.
     */
    public function addRecordWriteRule(RecordWriteRule $rule): void;

    /**
     * A guard asked before a record's draft changes or the record is
     * deleted, which may keep it to the person editing it.
     */
    public function addRecordWriteGuard(RecordWriteGuard $guard): void;

    /**
     * A check of the languages a custom role is limited to; every
     * registered one must pass. Without any, a role's languages can only
     * be kept or lifted.
     */
    public function addRoleLanguages(RoleLanguages $languages): void;

    /**
     * Lets several people sign in while `$access` allows it; with several
     * registered, every one must. Without any, only one administrator
     * signs in (`SignInLimit::soleAdministrator()`). Only Croon Pro registers one.
     */
    public function enableTeam(TeamAccess $access): void;

    /**
     * The interpreter of the conditions of fields and layout groups. Only
     * one package may register it; without one, conditions are stored but
     * never read.
     */
    public function setFieldConditions(FieldConditions $conditions): void;

    /**
     * Built panel code the panel imports when it starts, which calls its
     * `register()` with the panel's registries: a `.js` file under
     * `pro/panel/` or `extensions/<name>/panel/`, by its path from the
     * installation's folder (`extensions/acme/panel/main.js`).
     */
    public function addPanelModule(string $path): void;

    /**
     * Lets `models.create` make models of `$kind`, one the core does not
     * offer by itself (`form`); without it, they are refused with
     * `kind: pro_required`, and those already in the schema files are
     * kept as they are.
     */
    public function enableModelKind(ModelKind $kind): void;

    /**
     * An address sites call without signing in, served at `/api/{name}`
     * and below for GET, HEAD, POST, and OPTIONS. `$name` is lowercase
     * words joined by hyphens (`forms`), never one of the core's own
     * (`content`, `admin`, …), and registered once.
     */
    public function addPublicEndpoint(string $name, PublicEndpoint $endpoint): void;

    /**
     * Told of every write to a record, inside its transaction, after the
     * core's own observers, such as to delete a package's files with the
     * record that named them.
     */
    public function addRecordWatcher(RecordWatcher $watcher): void;

    /**
     * Work the scheduler runs each time it checks for due schedules, such
     * as deleting files that expired.
     */
    public function addHousekeeping(Housekeeping $task): void;
}
