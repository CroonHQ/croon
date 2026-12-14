<?php

declare(strict_types=1);

use Croon\Build\ContractStubs;
use Croon\Build\ExtensionContract;

/** The stubs written to a file, checked by PHP's own linter. */
function lintedStubs(): string
{
    $file = tempnam(sys_get_temp_dir(), 'croon-stubs-');
    file_put_contents((string) $file, ContractStubs::source());
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg((string) $file) . ' 2>&1', $output, $status);
    unlink((string) $file);

    expect($status)->toBe(0, implode("\n", $output));

    return ContractStubs::source();
}

it('writes stubs PHP parses, declaring every name of the contract', function (): void {
    $stubs = lintedStubs();
    $names = [
        ...ExtensionContract::INTERFACES,
        ...ExtensionContract::MADE_BY_EXTENSIONS,
        ...array_keys(ExtensionContract::MADE_BY_CROON),
        ...ExtensionContract::ENUMS,
    ];

    foreach ($names as $name) {
        $short = substr($name, (int) strrpos($name, '\\') + 1);
        $namespace = substr($name, 0, (int) strrpos($name, '\\'));

        expect($stubs)->toMatch('/namespace ' . preg_quote($namespace, '/') . ' \{(?:(?!\nnamespace ).)*\s(interface|class|enum) ' . $short . '\b/s');
    }
});

it('declares every Croon type the signatures name, so each one resolves', function (): void {
    $stubs = ContractStubs::source();
    preg_match_all('/^namespace ([\w\\\\]+) \{(?:(?!\nnamespace ).)*?\n    (?:final |abstract |readonly )*(?:interface|class|enum) (\w+)/sm', $stubs, $declared);
    $declarations = array_map(
        static fn(string $namespace, string $name): string => $namespace . '\\' . $name,
        $declared[1],
        $declared[2],
    );
    $signatures = (string) preg_replace('~^\s*(/\*\*|\*).*$~m', '', $stubs);
    preg_match_all('/\\\\(Croon\\\\[\w\\\\]+)/', $signatures, $used);

    expect(array_values(array_diff(array_unique($used[1]), $declarations)))->toBe([]);
});

it('keeps the promised members of a class Croon makes, and their types', function (): void {
    $stubs = ContractStubs::source();

    expect($stubs)->toContain('public function __construct(public array $kinds, public ?int $minSize = null')
        ->and($stubs)->toContain('public static function text(string $value): self {}')
        ->and($stubs)->not->toContain('function fromRow(')
        ->and($stubs)->toContain('public function __construct(\\Croon\\Extension\\Registry $registry, string $name)');
});
