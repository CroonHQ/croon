<?php

declare(strict_types=1);

use Croon\Build\ContractChanges;

const RELEASED_CONTRACT = <<<'TEXT'
    contract 1
    interface Croon\Extension\Registry
        addPanelModule(string $path): void
    interface Croon\Extension\Housekeeping
        run(DateTimeImmutable $now): void
    class Croon\Operations\NoInput, made by extensions
        __construct()
    enum Croon\Schema\ModelKind
        case Block = 'block'

    TEXT;

it('finds nothing that breaks a package when the contract only grows', function (string $before, string $after): void {
    expect(ContractChanges::breaking(RELEASED_CONTRACT, str_replace($before, $after, RELEASED_CONTRACT)))->toBe([]);
})->with([
    'nothing changed' => ['', ''],
    'a new interface' => ["enum Croon\\Schema\\ModelKind\n", "interface Croon\\Extension\\Later\n    later(): void\nenum Croon\\Schema\\ModelKind\n"],
    'a method Croon implements' => ["(string \$path): void\n", "(string \$path): void\n    addLater(): void\n"],
    'an optional parameter of a method Croon implements' => ['(string $path)', "(string \$path, int \$order = 0, ?string \$name = NULL)"],
    'an optional first parameter' => ['__construct()', '__construct(array $later = [])'],
    'a case of an enum' => ["case Block = 'block'", "case Block = 'block'\n    case Later = 'later'"],
]);

it('names what breaks a package already released', function (string $before, string $after, string $broken): void {
    expect(ContractChanges::breaking(RELEASED_CONTRACT, str_replace($before, $after, RELEASED_CONTRACT)))->toBe([$broken]);
})->with([
    'a removed method' => ["    addPanelModule(string \$path): void\n", '', 'removed or changed: interface Croon\Extension\Registry › addPanelModule(string $path): void'],
    'a changed type' => ['string $path', 'int $path', 'removed or changed: interface Croon\Extension\Registry › addPanelModule(string $path): void'],
    'a new required parameter' => ['string $path', 'string $path, int $order', 'removed or changed: interface Croon\Extension\Registry › addPanelModule(string $path): void'],
    'a removed case' => ["    case Block = 'block'\n", '', "removed or changed: enum Croon\\Schema\\ModelKind › case Block = 'block'"],
    'a renamed interface' => ["interface Croon\\Extension\\Housekeeping\n", "interface Croon\\Extension\\Cleaning\n", 'removed or changed: interface Croon\Extension\Housekeeping'],
    'a method added to an interface packages implement' => ["\$now): void\n", "\$now): void\n    later(): void\n", 'added to an interface packages implement: interface Croon\Extension\Housekeeping › later(): void'],
]);

it('refuses even an optional parameter on a method packages implement', function (): void {
    expect(ContractChanges::breaking(RELEASED_CONTRACT, str_replace('$now)', '$now, int $limit = 0)', RELEASED_CONTRACT)))->toHaveCount(2);
});
