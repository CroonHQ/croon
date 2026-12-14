<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Database\Migration;
use Croon\Operations\Operation;
use Croon\Schema\Conversions\Converter;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\ModelKind;
use Croon\Schema\Validations\Validation;
use LogicException;

/**
 * The registry an extension registers through, which the package that
 * brings extensions (Pro) makes for each one: what it names (field types,
 * operations, validations, migrations) must start with its name and a dot
 * (`acme.rating`), and its panel code must be in its own folder
 * (`extensions/acme/panel/`), so that extensions never collide with
 * Croon, Pro, or each other. Anything else throws, and Croon leaves the
 * extension out with `register_failed`. Record write rules and checks of
 * a role's languages pass through unnamed: they only refuse, so an
 * extension's can narrow what Croon and Pro allow, never widen it. The
 * interpreter of conditions is Pro's, and Croon takes only one, so an
 * extension that sets one is refused. Forms are Pro's too, and what they
 * open is refused to extensions: a model kind, an address sites call
 * without signing in (a surface nothing but the extension would guard),
 * and a watcher of record writes, which is handed the installation's
 * services, other packages' settings and private files among them; so is
 * housekeeping, which Pro's exports bring and is refused to them too. It
 * is Croon's own, so what a later Croon adds to the registry is decided
 * here too and an older Pro keeps loading. Part of the extension contract
 * (see https://croon.dev/docs/extensions).
 */
final readonly class ScopedRegistry implements Registry
{
    /**
     * What an extension may be called: lowercase letters and digits,
     * starting with a letter, so its name is also the first part of a
     * field type's and of an operation's, its tables (`acme_…`) never pass
     * for another extension's, and its migrations sort after the core's
     * (whose IDs start with a date).
     */
    public const string NAME = '/^[a-z][a-z0-9]*$/D';

    /**
     * @throws LogicException when `$name` is no extension's
     */
    public function __construct(
        private Registry $registry,
        private string $name,
    ) {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new LogicException(sprintf('"%s" is not the name of an extension: lowercase letters and digits, starting with a letter.', $name));
        }
    }

    public function addFieldType(FieldType $type): void
    {
        $this->registry->addFieldType($this->named($type, $type->name(), 'Field type'));
    }

    public function addOperation(Operation $operation): void
    {
        $this->registry->addOperation($this->named($operation, $operation->name(), 'Operation'));
    }

    public function addConversion(Converter $converter): void
    {
        $this->registry->addConversion($converter);
    }

    public function addValidation(Validation $validation): void
    {
        $this->registry->addValidation($this->named($validation, $validation->name(), 'Validation'));
    }

    public function addMigration(Migration $migration): void
    {
        $this->registry->addMigration($this->named($migration, $migration->id(), 'Migration'));
    }

    public function addRecordWriteRule(RecordWriteRule $rule): void
    {
        $this->registry->addRecordWriteRule($rule);
    }

    public function addRecordWriteGuard(RecordWriteGuard $guard): void
    {
        $this->registry->addRecordWriteGuard($guard);
    }

    public function addRoleLanguages(RoleLanguages $languages): void
    {
        $this->registry->addRoleLanguages($languages);
    }

    public function setFieldConditions(FieldConditions $conditions): void
    {
        throw new LogicException(sprintf('Extension "%s" cannot interpret conditions: Croon Pro does.', $this->name));
    }

    public function enableTeam(TeamAccess $access): void
    {
        throw new LogicException(sprintf('Extension "%s" cannot enable a team: Croon Pro does.', $this->name));
    }

    public function enableModelKind(ModelKind $kind): void
    {
        throw new LogicException(sprintf('Extension "%s" cannot enable a model kind: Croon Pro does.', $this->name));
    }

    public function addPublicEndpoint(string $name, PublicEndpoint $endpoint): void
    {
        throw new LogicException(sprintf('Extension "%s" cannot add a public endpoint.', $this->name));
    }

    public function addRecordWatcher(RecordWatcher $watcher): void
    {
        throw new LogicException(sprintf('Extension "%s" cannot watch record writes.', $this->name));
    }

    public function addHousekeeping(Housekeeping $task): void
    {
        throw new LogicException(sprintf('Extension "%s" cannot add housekeeping.', $this->name));
    }

    public function addPanelModule(string $path): void
    {
        $folder = 'extensions/' . $this->name . '/panel/';

        if (! str_starts_with($path, $folder)) {
            throw new LogicException(sprintf('Panel module "%s" of extension "%s" is not under %s.', $path, $this->name, $folder));
        }

        $this->registry->addPanelModule($path);
    }

    /**
     * @template T of object
     *
     * @param  T  $item
     * @return T
     */
    private function named(object $item, string $name, string $what): object
    {
        if (! str_starts_with($name, $this->name . '.')) {
            throw new LogicException(sprintf('%s "%s" of extension "%s" does not start with "%s.".', $what, $name, $this->name, $this->name));
        }

        return $item;
    }
}
