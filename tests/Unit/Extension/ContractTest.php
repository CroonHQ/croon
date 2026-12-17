<?php

declare(strict_types=1);

use Croon\Build\ContractChanges;
use Croon\Build\ExtensionContract;
use Croon\Extension\Contract;

/**
 * The contract's version, then its public signatures, one line each, in the
 * order the interfaces, classes, and enums declare them.
 */
function contractSignatures(): string
{
    $lines = ['contract ' . Contract::version()];

    foreach (ExtensionContract::INTERFACES as $name) {
        $interface = new ReflectionClass($name);
        $parents = $interface->getInterfaceNames();
        sort($parents);
        $lines[] = 'interface ' . $name . ($parents === [] ? '' : ' extends ' . implode(', ', $parents));
        array_push($lines, ...contractMembers($interface, null, false));
    }

    foreach (ExtensionContract::MADE_BY_EXTENSIONS as $name) {
        $lines[] = 'class ' . $name . ', made by extensions';
        array_push($lines, ...contractMembers(new ReflectionClass($name), null, true));
    }

    foreach (ExtensionContract::MADE_BY_CROON as $name => $members) {
        $lines[] = 'class ' . $name;
        array_push($lines, ...contractMembers(new ReflectionClass($name), $members, false));
    }

    foreach (ExtensionContract::ENUMS as $name) {
        $lines[] = 'enum ' . $name;

        foreach ((new ReflectionEnum($name))->getCases() as $case) {
            $lines[] = '    case ' . $case->name . ($case instanceof ReflectionEnumBackedCase ? ' = ' . contractValue($case->getBackingValue()) : '');
        }
    }

    return implode("\n", $lines) . "\n";
}

/**
 * The public members a class or interface declares itself: every one, or
 * those named in `$members`, which must all be there.
 *
 * @param  ReflectionClass<object>  $class
 * @param  list<string>|null  $members
 * @return list<string>
 */
function contractMembers(ReflectionClass $class, ?array $members, bool $constructor): array
{
    $lines = [];
    $found = [];
    $add = static function (string $name, string $line) use ($members, &$lines, &$found): void {
        if ($members === null || in_array($name, $members, true)) {
            $lines[] = '    ' . $line;
            $found[] = $name;
        }
    };

    foreach ($class->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
        if ($constant->getDeclaringClass()->name === $class->name) {
            $add($constant->name, 'const ' . $constant->name . ' = ' . contractValue($constant->getValue()));
        }
    }

    foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        if ($property->getDeclaringClass()->name === $class->name) {
            $add($property->name, ($property->isReadOnly() ? 'readonly ' : '') . contractType($property->getType(), $class->name) . ' $' . $property->name);
        }
    }

    foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->getDeclaringClass()->name === $class->name && (! $method->isConstructor() || $constructor)) {
            $add($method->name, ($method->isStatic() ? 'static ' : '') . $method->name
                . '(' . implode(', ', array_map(contractParameter(...), $method->getParameters())) . ')'
                . ($method->isConstructor() ? '' : ': ' . contractType($method->getReturnType(), $class->name)));
        }
    }

    expect(array_diff($members ?? [], $found))->toBe([], "{$class->name} lost a member of the contract.");

    return $lines;
}

/**
 * A type as declared. PHP 8.5 reflects `self` as the name of the class that
 * declares it, so a class naming itself is written back as `self`: the
 * contract reads the same on every PHP version Croon runs on.
 */
function contractType(?ReflectionType $type, ?string $self): string
{
    $written = (string) $type;

    return $self === null ? $written : (string) preg_replace('/(?<![\\\\\w])' . preg_quote($self, '/') . '(?![\\\\\w])/i', 'self', $written);
}

function contractParameter(ReflectionParameter $parameter): string
{
    $signature = contractType($parameter->getType(), $parameter->getDeclaringClass()?->name) . ' ' . ($parameter->isPassedByReference() ? '&' : '') . ($parameter->isVariadic() ? '...' : '') . '$' . $parameter->name;

    if (! $parameter->isDefaultValueAvailable()) {
        return $signature;
    }

    return $signature . ' = ' . contractValue($parameter->getDefaultValue());
}

function contractValue(mixed $value): string
{
    return match (true) {
        is_object($value) => 'new ' . $value::class,
        is_array($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        default => var_export($value, true),
    };
}

test('the extension contract keeps every signature it was released with', function (): void {
    $saved = __DIR__ . '/contract.txt';
    $released = (string) file_get_contents($saved);
    $current = contractSignatures();

    // Before 1.0 the contract may still change, and a new major version starts its own.
    if (Contract::version() > 0 && str_starts_with($released, 'contract ' . Contract::version() . "\n")) {
        expect(ContractChanges::breaking($released, $current))->toBe([], <<<'MESSAGE'
            This would break the Pro and the extensions already released for
            this major version, so it is never recorded: keep the signature,
            and add a capability as a new optional interface.
            MESSAGE);
    }

    if (getenv('CROON_WRITE_CONTRACT') === '1') {
        file_put_contents($saved, $current);
        $released = $current;
    }

    expect($current)->toBe($released, <<<'MESSAGE'
        The extension contract changed. Within a major version it only grows:
        never change or remove a signature, and add a capability as a new
        optional interface. To record an addition, run the test with
        CROON_WRITE_CONTRACT=1 and commit contract.txt.
        MESSAGE);
});

test('the extension contract names no Symfony type', function (): void {
    expect(contractSignatures())->not->toContain('Symfony\\');
});
