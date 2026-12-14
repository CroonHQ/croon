<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\Permission;
use Croon\Jobs\ConvertingModels;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldType;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\FieldTypes\FitsForms;
use Croon\Schema\FieldTypes\OnlyInForms;
use Croon\Schema\LiveSchema;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;

/**
 * Every model and field of the schema Croon runs on (`LiveSchema`: the
 * applied one, never changes pending in the files), in the model order
 * (collections and singletons, then blocks), the fields being converted
 * (`converting`), and the models whose records a migration changed while
 * it waits for an apply (`migrating`); those models refuse writes
 * meanwhile. `missingTypes` names the field types the schema uses that no
 * loaded package provides: fields of those types are locked and unserved
 * until their package is back, and can only be moved or deleted.
 * `typeOrigins` names the package each field type that is not the core's
 * comes from (`pro`, or an extension's name), as Croon loaded it, for
 * those who build models; the panel shows it in the model builder.
 * `modelKinds` names the kinds `models.create` makes (`form` only with a
 * package that enables it), and `formTypes` the field types a form may
 * have (`FitsForms`; a long text only when plain), and `formOnlyTypes`
 * those only a form may have (`OnlyInForms`). Any
 * signed-in actor may read it: editors need it to show their forms, agents
 * to understand the site. Those who manage the schema also get the whole
 * editorial menu (`navigation`, roles included) to arrange it; others read
 * it as it applies to them with `navigation.get`.
 */
final readonly class GetSchema implements Operation
{
    /**
     * @param  non-empty-list<ModelKind>  $kinds  the kinds `models.create` makes
     */
    public function __construct(
        private LiveSchema $schema,
        private ConvertingModels $converting,
        private FieldTypes $types,
        private array $kinds = [ModelKind::Collection, ModelKind::Singleton, ModelKind::Block],
    ) {}

    public function name(): string
    {
        return 'schema.get';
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
        return new Description(
            'Returns every model and field of the schema Croon runs on, the locales, what is being converted or migrated, the field types no loaded package provides (`missingTypes`), where non-core types come from (`typeOrigins`), the kinds of model `models.create` makes (`modelKinds`), the field types forms take (`formTypes`), and those only forms take (`formOnlyTypes`). Any signed-in actor may read it.',
            Shape::none(),
        );
    }

    public function parse(array $input): NoInput
    {
        return new NoInput();
    }

    public function execute(object $input, OperationContext $context): array
    {
        $schema = $this->schema->load();

        return [
            'hash' => $schema->hash(),
            'locales' => $schema->locales,
            'models' => $schema->orderedModels(),
            'converting' => $this->converting->fields(),
            'migrating' => $this->converting->migrating(),
            'missingTypes' => $this->missingTypes($schema),
            'typeOrigins' => (object) $this->types->origins(),
            'modelKinds' => array_map(static fn(ModelKind $kind): string => $kind->value, $this->kinds),
            'formTypes' => array_values(array_map(
                static fn(FieldType $type): string => $type->name(),
                array_filter($this->types->all(), static fn(FieldType $type): bool => $type instanceof FitsForms),
            )),
            'formOnlyTypes' => array_values(array_map(
                static fn(FieldType $type): string => $type->name(),
                array_filter($this->types->all(), static fn(FieldType $type): bool => $type instanceof OnlyInForms),
            )),
        ] + ($context->actor->can(Permission::ManageSchema) ? ['navigation' => $schema->navigation] : []);
    }

    /**
     * @return list<string>
     */
    private function missingTypes(Schema $schema): array
    {
        $missing = [];

        foreach ($schema->models() as $model) {
            foreach (array_filter($model->fields, fn(Field $field): bool => ! $this->types->provides($field)) as $field) {
                $missing[$field->type] = $field->type;
            }
        }

        return array_values($missing);
    }
}
