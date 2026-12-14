<?php

declare(strict_types=1);

namespace Croon\Operations\Dashboard;

use Croon\Auth\Permission;
use Croon\Content\ContentSummary;
use Croon\Extension\ProStatus;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;

/**
 * The dashboard's overview of the content the actor may read: records by
 * status for each collection and singleton, the latest edits, and records
 * created and published per week, of the models the actor reads only, so
 * the overview never shows more than records lists would;
 * API tokens are named only to those who manage them. It also gives the
 * version of a loaded Pro, beside Croon's from `/api/health`, here behind
 * a session so the public health check never says an installation has Pro.
 */
final readonly class GetDashboard implements Operation
{
    public function __construct(
        private LiveSchema $schema,
        private ContentSummary $summary,
        private ProStatus $pro,
    ) {}

    public function name(): string
    {
        return 'dashboard.get';
    }

    public function permission(): Permission
    {
        return Permission::ManageContent;
    }

    public function changesData(): bool
    {
        return false;
    }

    public function describe(): Description
    {
        return new Description(
            "Returns the dashboard's overview of the content the actor may read: records by status per model, the latest edits, records created and published per week, and the version of a loaded Pro.",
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
        $readable = array_values(array_filter(
            $schema->models(),
            static fn(Model $model): bool => $context->actor->access->scope->reads($model->id),
        ));

        return [
            ...$this->summary->summarize($readable, $schema, $context->now, $context->actor->can(Permission::ManageTokens)),
            'pro' => $this->pro->state === ProStatus::LOADED ? $this->pro->version : null,
        ];
    }
}
