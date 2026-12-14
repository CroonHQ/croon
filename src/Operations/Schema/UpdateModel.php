<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Content\Query\Sort;
use Croon\Content\RecordRepository;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\Layout;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaReader;

/**
 * Changes a model's settings: `apiKey`, `label`, `description`,
 * `publicRead`, `newRecordLocales` (`all` or `primary`, not for blocks),
 * `publishOnSave` (saving a record publishes it too; not for blocks),
 * `incompleteDrafts` (drafts may be saved before they are complete),
 * `allLocalesRequired` (every record in every public language), and
 * `personalData` (its records hold personal data, left out of export
 * packages unless asked), none for blocks, `titleField` (a field ID, or
 * null for the default title), `previewImageField` (a media or gallery
 * field, or null), `layout`, its tabs and groups as a whole (sections
 * without an `id` get one; `[]` or a list of field IDs removes them all),
 * `listColumns`, the columns of its record list (null for the automatic
 * ones), `defaultOrder` (collections; null for the default), and
 * `seoFallbacks` (null for none). Its kind and fields do not change here.
 * A model that switches to a manual order numbers its records in the
 * order its record list showed them, so each keeps its place.
 */
final readonly class UpdateModel extends SchemaChange
{
    public function __construct(SchemaEditor $editor, SchemaReader $reader, private RecordRepository $records)
    {
        parent::__construct($editor, $reader);
    }

    public function name(): string
    {
        return 'models.update';
    }

    public function describe(): Description
    {
        return new Description(
            'Changes the settings of a model and returns it; its kind and fields do not change here. Send only the properties to change; null clears `titleField`, `previewImageField`, `listColumns`, `defaultOrder`, and `seoFallbacks`.',
            Shape::object([
                'id' => Shape::string('ID of the model, `m_` followed by 12 lowercase letters or digits.'),
                'apiKey' => Shape::string('API name of the model, unique in the project.')->optional(),
                'label' => Shape::string('Name shown in the panel.')->optional(),
                'description' => Shape::string('Short description of the model.')->optional(),
                'publicRead' => Shape::boolean('Whether the Content API serves its records without a token.')->optional(),
                'newRecordLocales' => Shape::enum('Languages a new record is written in; not for blocks.', ['all', 'primary'])->optional(),
                'publishOnSave' => Shape::boolean('Whether saving a record also publishes it; not for blocks.')->optional(),
                'incompleteDrafts' => Shape::boolean('Whether drafts may be saved before they are complete; not for blocks.')->optional(),
                'allLocalesRequired' => Shape::boolean('Whether every record needs every public language; not for blocks.')->optional(),
                'personalData' => Shape::boolean('Whether its records hold personal data, left out of export packages unless asked; not for blocks.')->optional(),
                'titleField' => Shape::string('Field ID used as the record title, or null for the default title.')->nullable()->optional(),
                'previewImageField' => Shape::string('ID of a media or gallery field shown as the record preview, or null for none.')->nullable()->optional(),
                'layout' => Shape::any('Tabs and groups of the form as a whole; `[]` removes them; see https://croon.dev/docs/models.')->optional(),
                'listColumns' => Shape::any('Columns of the record list, or null for the automatic ones; see https://croon.dev/docs/models.')->optional(),
                'defaultOrder' => Shape::any('Order of the record list for collections, or null for the default; see https://croon.dev/docs/models.')->optional(),
                'seoFallbacks' => Shape::any('Fallbacks for SEO values, or null for none; see https://croon.dev/docs/models.')->optional(),
            ]),
        );
    }

    public function parse(array $input): SchemaInput
    {
        $parsed = SchemaInput::from($input, ['id' => SchemaInput::MODEL_ID]);
        $data = $parsed->data;

        if (array_key_exists('layout', $data)) {
            $data['layout'] = Layout::withGeneratedIds($data['layout']);
        }

        return new SchemaInput($parsed->ids, $data);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SchemaInput);
        $updated = null;

        $this->editor->change(function (Schema $schema) use ($input, &$updated): Schema {
            $previous = self::model($schema, $input->id('id'));
            $merged = self::merge($previous->toArray(), $input->data, ['kind', 'fields']);

            // Here null means "no title field", "automatic columns", or no
            // preview, order, or fallbacks, which files leave out.
            foreach (['titleField', 'previewImageField', 'listColumns', 'defaultOrder', 'seoFallbacks'] as $key) {
                if (array_key_exists($key, $merged) && $merged[$key] === null) {
                    unset($merged[$key]);
                }
            }

            $updated = $this->reader->model($merged);

            if ($updated->apiKey !== $previous->apiKey) {
                self::assertFreeModelName($updated->apiKey);
            }

            // In the change, so a schema file that fails to save rolls the positions back.
            if ($updated->defaultOrder?->isManual() === true && $previous->defaultOrder?->isManual() !== true) {
                $this->records->arrange($previous, Sort::byDefault($previous, $this->reader->types(), $schema->primaryLocale()));
            }

            return $schema->withModel($updated);
        });

        assert($updated instanceof Model);

        return ['model' => $updated];
    }
}
