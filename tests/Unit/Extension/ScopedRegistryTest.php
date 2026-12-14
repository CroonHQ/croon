<?php

declare(strict_types=1);

use Croon\Auth\Permission;
use Croon\Content\RecordChange;
use Croon\Database\Connection;
use Croon\Database\Migration;
use Croon\Extension\ExtensionServices;
use Croon\Extension\Housekeeping;
use Croon\Extension\PublicAnswer;
use Croon\Extension\PublicEndpoint;
use Croon\Extension\PublicRequest;
use Croon\Extension\PublicServices;
use Croon\Extension\RecordWatcher;
use Croon\Extension\Registrations;
use Croon\Extension\ScopedRegistry;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\TextType;
use Croon\Schema\ModelKind;
use Croon\Schema\Validations\Validation;
use Croon\Tests\Support\BooleanConditions;
use Croon\Tests\Support\RoleLanguagesPackage;

function namedValidation(string $name): Validation
{
    return new readonly class ($name) implements Validation {
        public function __construct(private string $name) {}

        public function name(): string
        {
            return $this->name;
        }

        public function normalize(mixed $config, FieldType $type, array $settings): mixed
        {
            return null;
        }

        public function check(mixed $value, mixed $config): ?string
        {
            return null;
        }
    };
}

function namedMigration(string $id): Migration
{
    return new readonly class ($id) implements Migration {
        public function __construct(private string $id) {}

        public function id(): string
        {
            return $this->id;
        }

        public function up(Connection $connection): void {}
    };
}

it('registers what carries the extension’s name, and its panel code in its folder', function (): void {
    $registrations = new Registrations();
    $registry = new ScopedRegistry($registrations, 'acme');
    $registry->addValidation(namedValidation('acme.even'));
    $registry->addMigration(namedMigration('acme.2026_11_27_create_ratings'));
    $registry->addPanelModule('extensions/acme/panel/main.js');
    $registry->addRoleLanguages($languages = new RoleLanguagesPackage());
    $catalogs = $registrations->catalogs();

    expect($catalogs->fieldTypes()->validations()->find('acme.even'))->not->toBeNull()
        ->and(array_map(static fn(Migration $migration): string => $migration->id(), $catalogs->migrations()))->toContain('acme.2026_11_27_create_ratings')
        ->and($catalogs->panelModules())->toBe(['extensions/acme/panel/main.js'])
        ->and($catalogs->roleLanguages())->toBe([$languages]);
});

function namedOperation(string $name): Operation
{
    return new readonly class ($name) implements Operation {
        public function __construct(private string $name) {}

        public function name(): string
        {
            return $this->name;
        }

        public function permission(): ?Permission
        {
            return null;
        }

        public function changesData(): bool
        {
            return false;
        }

        public function describe(): Description
        {
            return new Description('Lists ratings.', Shape::none());
        }

        public function parse(array $input): object
        {
            return new NoInput();
        }

        public function execute(object $input, OperationContext $context): array
        {
            return [];
        }
    };
}

it('refuses a name no extension may have', function (string $name): void {
    new ScopedRegistry(new Registrations(), $name);
})->throws(LogicException::class, 'is not the name of an extension')->with(['acme-polls', 'acme_polls', 'acme.polls', 'Acme', '2acme', '', "acme\n"]);

it('registers an operation whose name carries the extension’s', function (): void {
    $registrations = new Registrations();
    (new ScopedRegistry($registrations, 'acme'))->addOperation(namedOperation('acme.ratings.list'));

    expect(array_map(static fn(Operation $operation): string => $operation->name(), $registrations->catalogs()->operations()))->toBe(['acme.ratings.list']);
});

it('refuses what does not carry the extension’s name', function (Closure $add): void {
    $add(new ScopedRegistry(new Registrations(), 'acme'));
})->throws(LogicException::class)->with([
    'a field type of the core’s' => [static fn(ScopedRegistry $registry) => $registry->addFieldType(new TextType())],
    'an operation of the core’s' => [static fn(ScopedRegistry $registry) => $registry->addOperation(namedOperation('records.list'))],
    'a validation of the core’s' => [static fn(ScopedRegistry $registry) => $registry->addValidation(namedValidation('even'))],
    'a name that only starts like it' => [static fn(ScopedRegistry $registry) => $registry->addValidation(namedValidation('acmerating.even'))],
    'a migration of another extension' => [static fn(ScopedRegistry $registry) => $registry->addMigration(namedMigration('other.2026_11_27_create'))],
    'panel code of another extension' => [static fn(ScopedRegistry $registry) => $registry->addPanelModule('extensions/other/panel/main.js')],
    'panel code of Pro' => [static fn(ScopedRegistry $registry) => $registry->addPanelModule('pro/panel/main.js')],
    'an interpreter of conditions, which is Pro’s' => [static fn(ScopedRegistry $registry) => $registry->setFieldConditions(new BooleanConditions())],
    'a model kind, which Pro enables' => [static fn(ScopedRegistry $registry) => $registry->enableModelKind(ModelKind::Form)],
    'a public endpoint' => [static fn(ScopedRegistry $registry) => $registry->addPublicEndpoint('polls', new class implements PublicEndpoint {
        public function handle(PublicRequest $request, PublicServices $services): PublicAnswer
        {
            return PublicAnswer::json([]);
        }
    })],
    'a watcher of record writes' => [static fn(ScopedRegistry $registry) => $registry->addRecordWatcher(new class implements RecordWatcher {
        public function recordChanged(RecordChange $change, ExtensionServices $services): void {}
    })],
    'housekeeping' => [static fn(ScopedRegistry $registry) => $registry->addHousekeeping(new class implements Housekeeping {
        public function tidy(ExtensionServices $services): void {}
    })],
]);
