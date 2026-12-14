<?php

declare(strict_types=1);

use Croon\Auth\Access;
use Croon\Auth\Actor;
use Croon\Auth\ContentScope;
use Croon\Auth\Permission;
use Croon\Content\RecordChange;
use Croon\Database\Connection;
use Croon\Database\Migration;
use Croon\Database\Migrations\Migrations;
use Croon\Extension\Catalogs;
use Croon\Extension\Core;
use Croon\Extension\Extension;
use Croon\Extension\ExtensionServices;
use Croon\Extension\LoadedPackage;
use Croon\Extension\RecordWatcher;
use Croon\Extension\RecordWriteRule;
use Croon\Extension\Registry;
use Croon\Operations\Account\GetCurrentActor;
use Croon\Schema\Conversions\ConvertedValue;
use Croon\Schema\Conversions\Converter;
use Croon\Schema\Conversions\Converters;
use Croon\Schema\Conversions\RecordModels;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\NumberType;
use Croon\Schema\FieldTypes\TextType;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Presentation;
use Croon\Schema\Validations\Validation;
use Croon\Schema\Validations\Validations;
use Croon\Tests\Support\BooleanConditions;
use Croon\Tests\Support\RatingPackage\EvenValidation;
use Croon\Tests\Support\RatingPackage\PackageType;
use Croon\Tests\Support\RatingPackage\RatingPackage;
use Croon\Users\User;
use Croon\Users\UserStatus;

/**
 * A package that registers through `$register`, loaded as the extension
 * `acme` or as `$origin`.
 *
 * @param  Closure(Registry): void  $register
 */
function acmePackage(Closure $register, string $origin = 'acme'): LoadedPackage
{
    return new LoadedPackage($origin, new readonly class ($register) implements Extension {
        /**
         * @param  Closure(Registry): void  $register
         */
        public function __construct(private Closure $register) {}

        public function register(Registry $registry): void
        {
            ($this->register)($registry);
        }
    });
}

function ratingsMigration(string $id = 'acme.2026_11_26_000001_create_ratings'): Migration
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

/**
 * Refuses every change to a field whose API name is `locked`.
 */
function lockedFieldRule(): RecordWriteRule
{
    return new readonly class implements RecordWriteRule {
        public function allowsValue(Actor $actor, Model $model, Field $field, ?string $locale): bool
        {
            return $field->apiKey !== 'locked';
        }

        public function allowsLocale(Actor $actor, Model $model, ?string $locale): bool
        {
            return true;
        }
    };
}

/**
 * @param  list<string>|null  $locales  the languages the person's role edits
 */
function writingActor(?array $locales = null): Actor
{
    $user = new User('u_writer', 'writer@example.com', 'Writer', 'r_writer', UserStatus::Active, null, '2026-11-26 00:00:00');

    return Actor::user($user, new Access([Permission::ManageContent], ContentScope::of(null, $locales)));
}

function writtenField(string $apiKey): Field
{
    return new Field('f_' . $apiKey, $apiKey, 'text', ucfirst($apiKey), false, true, null, [], [], new Presentation('', '', 'input'));
}

test('the core registers the catalogs Croon ships with', function (): void {
    $catalogs = Catalogs::of(new Core());

    expect($catalogs->fieldTypes()->names())->toBe(FieldTypes::core()->names())
        ->and(array_map(static fn(Validation $validation): string => $validation->name(), $catalogs->fieldTypes()->validations()->all()))
        ->toBe(['unique', 'length', 'range', 'pattern', 'values', 'accepted'])
        ->and(count($catalogs->converters()->all()))->toBe(count(Converters::core(FieldTypes::core())->all()))
        ->and($catalogs->migrations())->toEqual(Migrations::all())
        ->and($catalogs->operations())->toBe([])
        ->and($catalogs->modelKinds())->toBe([ModelKind::Collection, ModelKind::Singleton, ModelKind::Block])
        ->and($catalogs->publicEndpoints())->toBe([])
        ->and($catalogs->recordWatchers())->toBe([]);
});

test('a package enables a kind of model once, and adds record watchers', function (): void {
    $observer = new class implements RecordWatcher {
        public function recordChanged(RecordChange $change, ExtensionServices $services): void {}
    };
    $catalogs = Catalogs::of(new Core(), acmePackage(static function (Registry $registry) use ($observer): void {
        $registry->enableModelKind(ModelKind::Form);
        $registry->enableModelKind(ModelKind::Form);
        $registry->enableModelKind(ModelKind::Block);
        $registry->addRecordWatcher($observer);
    }));

    expect($catalogs->modelKinds())->toBe([ModelKind::Collection, ModelKind::Singleton, ModelKind::Block, ModelKind::Form])
        ->and($catalogs->recordWatchers())->toBe([$observer]);
});

test('a package adds to every catalog after the core', function (): void {
    $converter = new readonly class implements Converter {
        public function targets(Field $field): array
        {
            return [];
        }

        public function convert(mixed $value, Field $from, Field $to, RecordModels $records): ConvertedValue
        {
            return ConvertedValue::kept($value);
        }
    };
    $operation = new GetCurrentActor();

    $catalogs = Catalogs::of(new Core(), acmePackage(static function (Registry $registry) use ($converter, $operation): void {
        $registry->addFieldType(RatingPackage::rating());
        $registry->addValidation(new EvenValidation());
        $registry->addConversion($converter);
        $registry->addMigration(ratingsMigration());
        $registry->addOperation($operation);
    }));
    $types = $catalogs->fieldTypes();

    expect($types->names())->toBe([...FieldTypes::core()->names(), 'acme.rating'])
        ->and($types->validations()->check(3, ['acme.even' => true]))->toBe('odd')
        ->and($types->validations()->normalize(['acme.even' => true], $types->find('acme.rating') ?? throw new LogicException(), []))
        ->toBe(['acme.even' => true])
        ->and(array_slice($catalogs->converters()->all(), -1))->toBe([$converter])
        ->and(array_map(static fn(Migration $migration): string => $migration->id(), array_slice($catalogs->migrations(), -1)))
        ->toBe(['acme.2026_11_26_000001_create_ratings'])
        ->and($catalogs->operations())->toBe([$operation]);
});

test('each field type that is not the core\'s comes from the package that registered it', function (): void {
    $types = Catalogs::of(
        new Core(),
        acmePackage(static fn(Registry $registry) => $registry->addFieldType(new PackageType('structuredText', new TextType(), [], ['input'])), LoadedPackage::PRO),
        acmePackage(static function (Registry $registry): void {
            $registry->addValidation(new EvenValidation());
            $registry->addFieldType(RatingPackage::rating());
        }),
    )->fieldTypes();

    expect($types->origins())->toBe(['structuredText' => 'pro', 'acme.rating' => 'acme'])
        ->and($types->origin('acme.rating'))->toBe('acme')
        ->and($types->origin('text'))->toBeNull()
        ->and($types->origin('gone.type'))->toBeNull()
        ->and(Catalogs::of(new Core())->fieldTypes()->origins())->toBe([]);
});

test('a package cannot register again what is already registered', function (Closure $register, string $message): void {
    expect(static fn(): Catalogs => Catalogs::of(new Core(), acmePackage($register)))
        ->toThrow(LogicException::class, $message);
})->with([
    'a field type' => [static fn(Registry $registry) => $registry->addFieldType(new NumberType()), 'Field type "number" is registered twice.'],
    'a validation' => [static fn(Registry $registry) => $registry->addValidation(Validations::core()->all()[0]), 'Validation "unique" is registered twice.'],
    'a migration' => [static fn(Registry $registry) => $registry->addMigration(Migrations::all()[0]), sprintf('Migration "%s" is registered twice.', Migrations::all()[0]->id())],
]);

test('a package is called as an extension may be, and what it registers has names the rest of Croon reads', function (Closure $register, string $origin, string $message): void {
    expect(static fn(): Catalogs => Catalogs::of(new Core(), acmePackage($register, $origin)))
        ->toThrow(LogicException::class, $message);
})->with([
    'a hyphen in its name' => [static fn(Registry $registry) => null, 'acme-polls', '"acme-polls" is not the name of a package.'],
    'a migration with another name' => [static fn(Registry $registry) => $registry->addMigration(ratingsMigration('other.create')), 'acme', 'Migration "other.create" does not start with "acme.".'],
    'a field type schema files cannot hold' => [static fn(Registry $registry) => $registry->addFieldType(new PackageType('acme.star-rating', new TextType(), [], ['input'])), 'acme', 'Field type "acme.star-rating" has a name schema files cannot hold.'],
]);

test('a field type cannot offer a validation nobody registered', function (): void {
    expect(static fn(): Catalogs => Catalogs::of(new Core(), acmePackage(static fn(Registry $registry) => $registry->addFieldType(RatingPackage::rating()))))
        ->toThrow(LogicException::class, 'Field type "acme.rating" offers validation "acme.even", which is not registered.');
});

test('a change passes only the record write rules that all allow it', function (): void {
    $rules = Catalogs::of(new Core(), acmePackage(static fn(Registry $registry) => $registry->addRecordWriteRule(lockedFieldRule())))->recordWriteRules();
    $model = new Model('m_pages0000000', 'page', ModelKind::Collection, 'Page', '');
    $everything = writingActor();
    $catalan = writingActor(['ca']);

    expect($rules->allowsValue($everything, $model, writtenField('title'), 'en'))->toBeTrue()
        ->and($rules->allowsValue($everything, $model, writtenField('locked'), 'en'))->toBeFalse()
        ->and($rules->allowsValue($catalan, $model, writtenField('title'), 'ca'))->toBeTrue()
        ->and($rules->allowsValue($catalan, $model, writtenField('title'), 'en'))->toBeFalse()
        ->and($rules->allowsValue($catalan, $model, writtenField('title'), null))->toBeFalse()
        ->and($rules->allowsLocale($catalan, $model, 'ca'))->toBeTrue()
        ->and($rules->allowsLocale($catalan, $model, null))->toBeFalse()
        ->and($rules->allowsLocale($everything, $model, null))->toBeTrue();
});

test('a package names panel code only where the web server serves it', function (): void {
    $register = static fn(string ...$paths): Catalogs => Catalogs::of(new Core(), acmePackage(static function (Registry $registry) use ($paths): void {
        foreach ($paths as $path) {
            $registry->addPanelModule($path);
        }
    }));

    expect($register('pro/panel/main.js', 'extensions/acmeblog/panel/assets/index-3f2a.js')->panelModules())
        ->toBe(['pro/panel/main.js', 'extensions/acmeblog/panel/assets/index-3f2a.js'])
        ->and(Catalogs::of(new Core())->panelModules())->toBe([]);

    foreach (['pro/main.js', 'extensions/acme/main.js', 'extensions/Acme/panel/main.js', 'extensions/acme-blog/panel/main.js', 'extensions/2acme/panel/main.js', 'pro/panel/../config.php', 'pro/panel/main.css', '/pro/panel/main.js', 'extensions/acme/panel/.hidden.js'] as $path) {
        expect(static fn(): Catalogs => $register($path))->toThrow(LogicException::class, $path);
    }

    expect(static fn(): Catalogs => $register('pro/panel/main.js', 'pro/panel/main.js'))
        ->toThrow(LogicException::class, 'Panel module "pro/panel/main.js" is registered twice.');
});

test('one package at most interprets conditions, through the field types', function (): void {
    $conditions = new BooleanConditions();

    expect(Catalogs::of(new Core())->fieldTypes()->conditions())->toBeNull()
        ->and(Catalogs::of(new Core(), new LoadedPackage(LoadedPackage::PRO, $conditions))->fieldTypes()->conditions())->toBe($conditions)
        ->and(static fn(): Catalogs => Catalogs::of(new Core(), new LoadedPackage(LoadedPackage::PRO, $conditions), acmePackage(static fn(Registry $registry) => $registry->setFieldConditions($conditions))))
        ->toThrow(LogicException::class, 'Field conditions are registered twice.');
});
