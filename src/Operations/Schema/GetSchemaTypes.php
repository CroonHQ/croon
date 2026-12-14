<?php

declare(strict_types=1);

namespace Croon\Operations\Schema;

use Croon\Auth\Permission;
use Croon\Content\TypeScript\SiteTypes;
use Croon\Operations\Description;
use Croon\Operations\NoInput;
use Croon\Operations\Operation;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Schema\LiveSchema;

/**
 * The TypeScript types of the Content API for the schema Croon runs on
 * (`LiveSchema`, never changes pending in the files), as the text of one
 * file a site saves, with the hash of the schema they describe, so a site
 * can tell when its copy is old. Any signed-in actor may read them, as
 * they may read the schema: the types say nothing it does not.
 */
final readonly class GetSchemaTypes implements Operation
{
    public function __construct(
        private LiveSchema $schema,
        private SiteTypes $types,
    ) {}

    public function name(): string
    {
        return 'schema.types';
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
            'Returns the TypeScript types of the Content API for the schema Croon runs on: one type per model and block as sites read their records, and the types of assets, links, SEO, and what the field types of installed packages declare. Save `typescript` in the site as `fileName`, and again after the schema changes (`hash` tells). Any signed-in actor may read it.',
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
            'fileName' => SiteTypes::FILE_NAME,
            'typescript' => $this->types->generate($schema),
        ];
    }
}
