<?php

declare(strict_types=1);

namespace Croon\Schema\FieldTypes;

use Croon\Extension\FieldConditions;
use Croon\Schema\Field;
use Croon\Schema\Validations\Validations;
use LogicException;

/**
 * Catalog of the field types an installation understands, with the
 * validations they may have: each type names its validations, and this
 * catalog holds the ones those names stand for. It also holds the
 * interpreter of fields' conditions, when a package registers one, since
 * it decides how fields behave wherever their values are checked or read.
 */
final readonly class FieldTypes
{
    /**
     * What a type name looks like: `text`, `longText`, or with the name of
     * the extension it comes from (`ScopedRegistry::NAME`), `acme.rating`.
     */
    public const string NAME_PATTERN = '/^(?:[a-z][A-Za-z0-9]*|[a-z][a-z0-9]*(?:\.[a-z][A-Za-z0-9]*)+)$/D';

    /** @var array<string, FieldType> */
    private array $types;

    private Validations $validations;

    /** @var array<string, string> */
    private array $origins;

    private ?FieldConditions $conditions;

    /**
     * @param  list<FieldType>  $types
     * @param  array<string, string>  $origins  the package each type comes from (`pro`, an extension's name), by type name; the core's are not listed
     */
    public function __construct(array $types, Validations $validations, array $origins = [], ?FieldConditions $conditions = null)
    {
        $this->validations = $validations;
        $this->conditions = $conditions;
        $byName = [];

        foreach ($types as $type) {
            if (preg_match(self::NAME_PATTERN, $type->name()) !== 1) {
                throw new LogicException(sprintf('Field type "%s" has a name schema files cannot hold.', $type->name()));
            }

            $byName[$type->name()] = $byName[$type->name()] ?? $type;

            if ($byName[$type->name()] !== $type) {
                throw new LogicException(sprintf('Field type "%s" is registered twice.', $type->name()));
            }

            foreach ($type->validations() as $name) {
                if ($this->validations->find($name) === null) {
                    throw new LogicException(sprintf('Field type "%s" offers validation "%s", which is not registered.', $type->name(), $name));
                }
            }
        }

        $this->types = $byName;
        $this->origins = array_intersect_key($origins, $byName);
    }

    /**
     * The field types Croon ships with.
     */
    public static function core(): self
    {
        return new self([
            new TextType(),
            new LongTextType(),
            new NumberType(),
            new BooleanType(),
            new DateTimeType(),
            new SelectType(),
            new SelectType(multiple: true),
            new UrlType(),
            new EmailType(),
            new RelationType(),
            new RelationType(multiple: true),
            new LinkType(),
            new SlugType(),
            new ColorType(),
            new JsonType(),
            new LocationType(),
            new MediaType(),
            new MediaType(multiple: true),
            new BlocksType(),
            new SeoType(),
        ], Validations::core());
    }

    /**
     * @return list<FieldType>
     */
    public function all(): array
    {
        return array_values($this->types);
    }

    public function validations(): Validations
    {
        return $this->validations;
    }

    /**
     * The interpreter of the conditions of fields and layout groups, or
     * null when no package registers one: conditions are then stored but
     * never read.
     */
    public function conditions(): ?FieldConditions
    {
        return $this->conditions;
    }

    /**
     * Whether `$field` has a type this installation provides. A field read
     * from the schema may not: its type comes from a package that is not
     * loaded, and until it is back the field is locked (see
     * https://croon.dev/docs/extensions).
     */
    public function provides(Field $field): bool
    {
        return isset($this->types[$field->type]);
    }

    /**
     * Whether `$field` needs a value: a required field whose type is not
     * always answered (`AlwaysAnswered`). A yes or no a schema file marks
     * required, written before it could not be, needs none.
     */
    public function requires(Field $field): bool
    {
        return $field->required && ! $this->find($field->type) instanceof AlwaysAnswered;
    }

    /**
     * The value `$field` starts new records and blocks at: its default, or,
     * without one, the starting value of a type that is always answered
     * (`false` for a yes or no). The schema keeps the field as written, so
     * its hash does not change.
     */
    public function startingValue(Field $field): mixed
    {
        $type = $this->find($field->type);

        return $field->default ?? ($type instanceof AlwaysAnswered ? $type->startingValue($field->settings) : null);
    }

    /**
     * The package the type named `$name` comes from: `pro` for Croon Pro,
     * an extension's name, or null for the core's (and for a type this
     * installation does not provide).
     */
    public function origin(string $name): ?string
    {
        return $this->origins[$name] ?? null;
    }

    /**
     * The package each type that is not the core's comes from, by type
     * name, in the order they registered.
     *
     * @return array<string, string>
     */
    public function origins(): array
    {
        return $this->origins;
    }

    public function find(string $name): ?FieldType
    {
        return $this->types[$name] ?? null;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->types);
    }
}
