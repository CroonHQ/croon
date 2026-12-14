<?php

declare(strict_types=1);

namespace Croon\Operations\ContentApi;

use Croon\Auth\Permission;
use Croon\Content\ContentReader;
use Croon\Content\Query\ContentQuery;
use Croon\Content\Versions;
use Croon\Operations\Description;
use Croon\Operations\InvalidQuery;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\LiveSchema;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Validation\ValidationFailed;

/**
 * Runs a Content API query for a person in the panel, as the Try it button
 * of a model's API examples does, without a content token ever reaching
 * the browser: `model` (its API name) and `query` (the query string of
 * `GET /api/content/{model}`, up to 2,000 characters). It answers the body
 * the Content API gives for published content, read by the same code
 * (`ContentQuery`, `ContentReader::model()`): a page of a collection, or
 * a singleton's record.
 *
 * An unknown model, or a block model, answers 404 with the Content API's
 * wording. The actor needs `read` on the model (`forbidden`), and
 * included records come only from models it reads. Drafts are never
 * served: `preview=true` is `forbidden`, as it is for a content token
 * without preview, and so hidden languages are refused as the Content
 * API refuses them (`locale: invalid`). Parameters the Content API
 * refuses answer the same 400 problem (`InvalidQuery`). Content tokens
 * read every language, and so does every role: a role's languages limit
 * only what it edits.
 */
final readonly class QueryContent implements Operation
{
    public const int MAXIMUM_QUERY_LENGTH = 2000;

    public function __construct(
        private LiveSchema $schema,
        private FieldTypes $types,
        private ContentReader $reader,
    ) {}

    public function name(): string
    {
        return 'contentApi.query';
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
            'Runs a Content API query for a model as published content, as the Content API would answer it, and returns its body. Drafts are never served, so `preview=true` is refused.',
            Shape::object([
                'model' => Shape::string('API name of the model, as in the Content API address.'),
                'query' => Shape::string('Query string of `GET /api/content/{model}` (see https://croon.dev/docs/content-api); empty for none.', 2000)->optional(),
            ]),
        );
    }

    public function parse(array $input): QueryContentInput
    {
        $model = $input['model'] ?? null;

        if (! is_string($model) || $model === '') {
            throw new ValidationFailed(['model' => $model === null ? 'required' : 'invalid']);
        }

        $query = $input['query'] ?? '';

        if (! is_string($query)) {
            throw new ValidationFailed(['query' => 'invalid']);
        }

        if (strlen($query) > self::MAXIMUM_QUERY_LENGTH) {
            throw new ValidationFailed(['query' => 'too_long']);
        }

        return new QueryContentInput($model, ltrim($query, '?'));
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof QueryContentInput);
        $schema = $this->schema->load();
        $model = $schema->modelByApiKey($input->model);

        if ($model === null || ! $model->kind->holdsContent()) {
            throw new ResourceNotFound(sprintf('Model "%s" does not exist.', $input->model), 'This content type does not exist.');
        }

        $scope = $context->actor->access->scope;

        if (! $scope->reads($model->id)) {
            throw new OperationDenied('forbidden');
        }

        // Decoded as PHP decodes the query string of a request to the Content API.
        parse_str($input->query, $parameters);

        try {
            $query = ContentQuery::parse($parameters, $model, $schema, $this->types, $model->kind !== ModelKind::Singleton);
        } catch (ValidationFailed $exception) {
            throw new InvalidQuery($exception->errors);
        }

        if ($query->preview) {
            throw new OperationDenied('forbidden');
        }

        return $this->reader->model($model, $schema, $query, static fn(Model $related): bool => $scope->reads($related->id), Versions::published());
    }
}
