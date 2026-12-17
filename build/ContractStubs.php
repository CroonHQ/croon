<?php

declare(strict_types=1);

namespace Croon\Build;

use ReflectionClass;
use ReflectionClassConstant;
use ReflectionEnum;
use ReflectionEnumBackedCase;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use RuntimeException;
use UnitEnum;

/**
 * PHP stubs of the extension contract (`ExtensionContract`), which the
 * extension kit ships so an author's editor and PHPStan know Croon's types
 * without a copy of its source: each interface whole, each class with the
 * members the contract promises, and each enum with its cases, with their
 * docblocks and the imports those docblocks read. Bodies are empty: the
 * stubs describe, Croon runs.
 */
final readonly class ContractStubs
{
    /**
     * The stubs, one namespace block per class or interface so each keeps
     * the imports of its own file.
     */
    public static function source(): string
    {
        $blocks = [];

        foreach (ExtensionContract::INTERFACES as $name) {
            $blocks[] = self::block(new ReflectionClass($name), null, false);
        }

        foreach (ExtensionContract::MADE_BY_EXTENSIONS as $name) {
            $blocks[] = self::block(new ReflectionClass($name), null, true);
        }

        foreach (ExtensionContract::MADE_BY_CROON as $name => $members) {
            $blocks[] = self::block(new ReflectionClass($name), $members, false);
        }

        foreach (ExtensionContract::ENUMS as $name) {
            $blocks[] = self::enumBlock(new ReflectionEnum($name));
        }

        foreach (self::opaque(implode("\n", $blocks)) as $name) {
            $blocks[] = self::opaqueBlock(new ReflectionClass($name));
        }

        return "<?php\n\n"
            . "// Stubs of Croon's extension contract, written by the extension kit's build\n"
            . "// (bin/write-extension-stubs). For editors and static analysis only: never load it.\n\n"
            . implode("\n", $blocks);
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @param  list<string>|null  $members  the promised members, or null for every public one
     */
    private static function block(ReflectionClass $class, ?array $members, bool $constructor): string
    {
        $body = [];
        $promised = static fn(string $name): bool => $members === null || in_array($name, $members, true);

        foreach ($class->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
            if ($constant->getDeclaringClass()->name === $class->name && $promised($constant->name)) {
                $type = $constant->hasType() ? self::type($constant->getType(), $class->name) . ' ' : '';
                $body[] = self::doc($constant->getDocComment(), '    ')
                    . "    public const {$type}{$constant->name} = " . self::value($constant->getValue()) . ';';
            }
        }

        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $declared = $property->getDeclaringClass()->name === $class->name;

            if ($declared && $promised($property->name) && ! ($constructor && $property->isPromoted())) {
                $body[] = self::doc($property->getDocComment() ?: self::promotedDoc($class, $property->name), '    ')
                    . '    public ' . ($property->isStatic() ? 'static ' : '') . self::readonly($property, $class)
                    . self::type($property->getType(), $class->name) . ' $' . $property->name . ';';
            }
        }

        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $wanted = $method->isConstructor() ? $constructor : $promised($method->name);

            if ($method->getDeclaringClass()->name === $class->name && $wanted) {
                $body[] = self::method($method, $class->isInterface());
            }
        }

        return self::wrap($class, self::declaration($class), $body);
    }

    /**
     * @param  ReflectionEnum<UnitEnum>  $enum
     */
    private static function enumBlock(ReflectionEnum $enum): string
    {
        $body = [];

        foreach ($enum->getCases() as $case) {
            $body[] = '    case ' . $case->name
                . ($case instanceof ReflectionEnumBackedCase ? ' = ' . self::value($case->getBackingValue()) : '') . ';';
        }

        $backing = $enum->getBackingType();

        return self::wrap($enum, 'enum ' . $enum->getShortName() . ($backing === null ? '' : ': ' . $backing), $body);
    }

    /**
     * @param  ReflectionClass<object>  $class
     * @param  list<string>  $body
     */
    private static function wrap(ReflectionClass $class, string $declaration, array $body): string
    {
        $imports = self::imports($class);

        return 'namespace ' . $class->getNamespaceName() . " {\n"
            . ($imports === [] ? '' : implode("\n", array_map(static fn(string $line): string => '    ' . $line, $imports)) . "\n\n")
            . self::doc($class->getDocComment(), '    ')
            . '    ' . $declaration . "\n    {\n"
            . implode("\n\n", array_map(self::indent(...), $body))
            . ($body === [] ? '' : "\n")
            . "    }\n}\n";
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private static function declaration(ReflectionClass $class): string
    {
        $interfaces = array_map(static fn(string $name): string => '\\' . $name, $class->getInterfaceNames());
        sort($interfaces);

        if ($class->isInterface()) {
            return 'interface ' . $class->getShortName() . ($interfaces === [] ? '' : ' extends ' . implode(', ', $interfaces));
        }

        $parent = $class->getParentClass();
        $own = $parent === false ? $interfaces : array_values(array_diff($interfaces, array_map(
            static fn(string $name): string => '\\' . $name,
            $parent->getInterfaceNames(),
        )));

        return ($class->isFinal() ? 'final ' : '') . ($class->isAbstract() ? 'abstract ' : '')
            . ($class->isReadOnly() ? 'readonly ' : '') . 'class ' . $class->getShortName()
            . ($parent === false ? '' : ' extends \\' . $parent->name)
            . ($own === [] ? '' : ' implements ' . implode(', ', $own));
    }

    private static function method(ReflectionMethod $method, bool $abstract): string
    {
        $signature = 'public ' . ($method->isStatic() ? 'static ' : '') . 'function ' . $method->name
            . '(' . implode(', ', array_map(self::parameter(...), $method->getParameters())) . ')'
            . ($method->hasReturnType() ? ': ' . self::type($method->getReturnType(), $method->getDeclaringClass()->name) : '');

        return self::doc($method->getDocComment(), '    ') . '    ' . $signature . ($abstract ? ';' : ' {}');
    }

    /**
     * A parameter as declared; a promoted public one keeps its promotion, so
     * the constructor's docblock types its property too. A private or
     * protected one is a plain parameter: its property is not the
     * contract's.
     */
    private static function parameter(ReflectionParameter $parameter): string
    {
        $property = $parameter->isPromoted() ? $parameter->getDeclaringClass()?->getProperty($parameter->name) : null;
        $promoted = $property !== null && $property->isPublic()
            ? 'public ' . self::readonly($property, $property->getDeclaringClass())
            : '';
        $signature = $promoted . ($parameter->hasType() ? self::type($parameter->getType(), $parameter->getDeclaringClass()?->name) . ' ' : '')
            . ($parameter->isPassedByReference() ? '&' : '') . ($parameter->isVariadic() ? '...' : '')
            . '$' . $parameter->name;

        if (! $parameter->isDefaultValueAvailable()) {
            return $signature;
        }

        $constant = $parameter->isDefaultValueConstant() ? $parameter->getDefaultValueConstantName() : null;

        return $signature . ' = ' . ($constant === null ? self::value($parameter->getDefaultValue()) : '\\' . ltrim($constant, '\\'));
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private static function readonly(ReflectionProperty $property, ReflectionClass $class): string
    {
        return $property->isReadOnly() && ! $class->isReadOnly() ? 'readonly ' : '';
    }

    /**
     * The type the constructor's docblock gives a promoted property, as a
     * docblock of its own, for a class whose constructor the stubs leave out.
     *
     * @param  ReflectionClass<object>  $class
     */
    private static function promotedDoc(ReflectionClass $class, string $name): string|false
    {
        $comment = $class->getConstructor()?->getDocComment();

        if (! is_string($comment) || preg_match('/@param\s+(.+?)\s+\$' . preg_quote($name, '/') . '\b/', $comment, $match) !== 1) {
            return false;
        }

        return '/** @var ' . $match[1] . ' */';
    }

    /**
     * The classes the stubs' signatures name that the contract does not
     * list, such as a type Croon passes but no extension reads: the stubs
     * declare each with no members, so the names resolve.
     *
     * @return list<class-string>
     */
    private static function opaque(string $stubs): array
    {
        preg_match_all('/^\s*(?:final |abstract |readonly )*(?:interface|class|enum) (\w+)/m', $stubs, $declarations);
        preg_match_all('/^namespace ([\w\\\\]+)/m', $stubs, $namespaces);
        $signatures = (string) preg_replace('~^\s*(/\*\*|\*).*$~m', '', $stubs);
        preg_match_all('/\\\\(Croon\\\\[\w\\\\]+)/', $signatures, $used);
        $declared = array_map(
            static fn(string $namespace, string $name): string => $namespace . '\\' . $name,
            $namespaces[1],
            $declarations[1],
        );
        $missing = array_values(array_unique(array_diff($used[1], $declared)));
        sort($missing);

        return array_values(array_filter($missing, static fn(string $name): bool => class_exists($name) || interface_exists($name)));
    }

    /**
     * @param  ReflectionClass<object>  $class
     */
    private static function opaqueBlock(ReflectionClass $class): string
    {
        return 'namespace ' . $class->getNamespaceName() . " {\n"
            . "    /** Not part of the extension contract: Croon passes it, and extensions only hand it on. */\n"
            . '    ' . ($class->isInterface() ? 'interface ' : 'final class ') . $class->getShortName() . "\n    {\n    }\n}\n";
    }

    /**
     * A type as declared. PHP 8.5 reflects `self` as the name of the class
     * that declares it, so a class naming itself is written back as `self`:
     * the stubs read the same on every PHP version Croon runs on.
     */
    private static function type(?ReflectionType $type, ?string $self = null): string
    {
        return match (true) {
            $type instanceof ReflectionNamedType => ($type->allowsNull() && $type->getName() !== 'mixed' && $type->getName() !== 'null' ? '?' : '')
                . self::typeName($type, $self),
            $type instanceof ReflectionUnionType => implode('|', array_map(
                static fn(ReflectionType $part): string => $part instanceof ReflectionIntersectionType ? '(' . self::type($part, $self) . ')' : self::type($part, $self),
                $type->getTypes(),
            )),
            $type instanceof ReflectionIntersectionType => implode('&', array_map(
                static fn(ReflectionType $part): string => self::type($part, $self),
                $type->getTypes(),
            )),
            default => throw new RuntimeException('A contract signature has no type where one is needed.'),
        };
    }

    private static function typeName(ReflectionNamedType $type, ?string $self): string
    {
        $name = $type->getName();

        return match (true) {
            $self !== null && strcasecmp($name, $self) === 0 => 'self',
            $type->isBuiltin(), in_array($name, ['self', 'static'], true) => $name,
            default => '\\' . $name,
        };
    }

    private static function value(mixed $value): string
    {
        return match (true) {
            is_object($value) => 'new \\' . $value::class . '()',
            is_array($value) => self::arrayValue($value),
            $value === null => 'null',
            default => var_export($value, true),
        };
    }

    /**
     * @param  array<mixed>  $value
     */
    private static function arrayValue(array $value): string
    {
        $list = array_is_list($value);
        $items = [];

        foreach ($value as $key => $item) {
            $items[] = ($list ? '' : var_export($key, true) . ' => ') . self::value($item);
        }

        return '[' . implode(', ', $items) . ']';
    }

    /**
     * The `use` lines of the file that declares `$class`, which its
     * docblocks may name types through.
     *
     * @param  ReflectionClass<object>  $class
     * @return list<string>
     */
    private static function imports(ReflectionClass $class): array
    {
        $file = $class->getFileName();
        $source = $file === false ? false : file_get_contents($file);

        if ($source === false) {
            throw new RuntimeException("The source of {$class->name} cannot be read.");
        }

        preg_match_all('/^use [^;(]+;$/m', $source, $matches);

        return $matches[0];
    }

    private static function doc(string|false $comment, string $indent): string
    {
        if ($comment === false) {
            return '';
        }

        return $indent . implode("\n" . $indent, array_map(
            static fn(string $line): string => ltrim($line) === '' ? '' : (str_starts_with(ltrim($line), '*') ? ' ' . ltrim($line) : ltrim($line)),
            explode("\n", $comment),
        )) . "\n";
    }

    private static function indent(string $member): string
    {
        return implode("\n", array_map(
            static fn(string $line): string => $line === '' ? '' : '    ' . $line,
            explode("\n", $member),
        ));
    }
}
