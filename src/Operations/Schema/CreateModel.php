<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Ids;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaReader;
use Croon\Validation\ValidationFailed;

/**
 * Creates an empty model: `apiKey`, `kind`, `label`, and the optional
 * settings `models.update` takes that name no field, such as
 * `description`, `publicRead`, `newRecordLocales`, `publishOnSave`,
 * `incompleteDrafts`, `allLocalesRequired`, `personalData`, and a `defaultOrder` by
 * `updatedAt` or `title` (a new model has no fields to order by). The
 * internal ID is generated. A kind the core does not offer by itself
 * (`form`) needs a package that enables it, or it is refused with
 * `kind: pro_required`.
 */
final readonly class CreateModel extends SchemaChange
{
    /**
     * @param  non-empty-list<ModelKind>  $kinds  the kinds it makes
     */
    public function __construct(
        SchemaEditor $editor,
        SchemaReader $reader,
        private array $kinds = [ModelKind::Collection, ModelKind::Singleton, ModelKind::Block],
    ) {
        parent::__construct($editor, $reader);
    }

    public function name(): string
    {
        return 'models.create';
    }

    public function describe(): Description
    {
        return new Description(
            'Creates an empty model and returns it; its ID is generated and fields are added with `fields.create`, and the settings that name a field with `models.update`. Refused when schema editing is locked.',
            Shape::object([
                'apiKey' => Shape::string('API name of the model, unique in the project.'),
                'kind' => Shape::enum('Kind of model.', array_map(static fn(ModelKind $kind): string => $kind->value, $this->kinds)),
                'label' => Shape::string('Name shown in the panel.'),
                'description' => Shape::string('Short description of the model.')->optional(),
                'publicRead' => Shape::boolean('Whether the Content API serves its records without a token.')->optional(),
                'newRecordLocales' => Shape::enum('Languages a new record is written in; not for blocks.', ['all', 'primary'])->optional(),
                'publishOnSave' => Shape::boolean('Whether saving a record also publishes it; not for blocks.')->optional(),
                'incompleteDrafts' => Shape::boolean('Whether drafts may be saved before they are complete; not for blocks.')->optional(),
                'allLocalesRequired' => Shape::boolean('Whether every record needs every public language; not for blocks.')->optional(),
                'personalData' => Shape::boolean('Whether its records hold personal data, left out of export packages unless asked; not for blocks.')->optional(),
                'defaultOrder' => Shape::any('Order of the record list, `{by, direction}` with `by` being `updatedAt` or `title`; see https://croon.dev/docs/models.')->optional(),
            ]),
        );
    }

    public function parse(array $input): Model
    {
        $refused = array_intersect_key($input, ['id' => true, 'fields' => true]);

        if ($refused !== []) {
            throw new ValidationFailed(array_map(static fn(): string => 'unknown', $refused));
        }

        $model = $this->reader->model(['id' => Ids::model(), 'fields' => []] + $input);

        self::assertFreeModelName($model->apiKey);

        if (! in_array($model->kind, $this->kinds, true)) {
            throw new ValidationFailed(['kind' => 'pro_required']);
        }

        return $model;
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof Model);
        $this->editor->change(static fn(Schema $schema): Schema => $schema->withModel($input));

        return ['model' => $input];
    }
}
