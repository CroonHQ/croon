<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\ModelKind;
use Croon\Schema\ModelOrder;
use Croon\Schema\Schema;
use Croon\Support\Lists;
use Croon\Validation\ValidationFailed;

/**
 * Sets the order the panel's Schema area lists models in: `ids`
 * names every collection and singleton once, or every block once, in the
 * new order. Models and blocks keep separate orders, so one call never
 * mixes them (`mixed_kinds`); IDs the schema lacks are `unknown_model`,
 * and so are forms, which are listed in API name order,
 * and a list that leaves models of its kind out is `incomplete`. The order
 * is saved in `project.json` (see `ModelOrder`), like every structural
 * change, and leaves the editorial menu as it is.
 */
final readonly class ReorderModels extends SchemaChange
{
    public function name(): string
    {
        return 'models.reorder';
    }

    public function describe(): Description
    {
        return new Description(
            'Sets the order the panel lists models in; `ids` names every collection and singleton, or every block, never both kinds at once.',
            Shape::object([
                'ids' => Shape::list('Every model ID of one kind once, in the new order.', Shape::string('ID of a model.')),
            ]),
        );
    }

    public function parse(array $input): SchemaInput
    {
        $unknown = array_diff(array_map(strval(...), array_keys($input)), ['ids']);

        if ($unknown !== []) {
            throw new ValidationFailed(array_fill_keys($unknown, 'unknown'));
        }

        if (in_array(Lists::uniqueStrings($input['ids'] ?? null), [null, []], true)) {
            throw new ValidationFailed(['ids' => array_key_exists('ids', $input) ? 'invalid' : 'required']);
        }

        return SchemaInput::from($input, []);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SchemaInput);
        $ids = Lists::uniqueStrings($input->data['ids'] ?? null) ?? [];

        $this->editor->change(static function (Schema $schema) use ($ids): Schema {
            $kinds = [];

            foreach ($ids as $id) {
                $model = $schema->model($id);

                // Forms have no order of their own: they are listed by API name.
                if ($model === null || $model->kind->holdsSubmissions()) {
                    throw new ValidationFailed(['ids' => 'unknown_model']);
                }

                $kinds[$model->kind === ModelKind::Block ? 'blocks' : 'models'] = true;
            }

            if (count($kinds) > 1) {
                throw new ValidationFailed(['ids' => 'mixed_kinds']);
            }

            $blocks = isset($kinds['blocks']);

            if (count($ids) !== count($blocks ? $schema->blockModelIds() : $schema->contentModelIds())) {
                throw new ValidationFailed(['ids' => 'incomplete']);
            }

            $order = $schema->modelOrder;

            return $schema->withModelOrder($blocks ? new ModelOrder($order->models, $ids) : new ModelOrder($ids, $order->blocks));
        });

        return ['ids' => $ids];
    }
}
