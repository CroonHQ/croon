<?php

declare(strict_types=1);

use Croon\Config\Environment;
use Croon\Config\SchemaEditing;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;
use Symfony\Component\HttpFoundation\Response;

/**
 * Arranges models or blocks as the fixture's admin, or as the actor behind `$credentials`.
 */
function reorderModels(ContentFixture $content, mixed $ids, ?string $credentials = null): Response
{
    return operation($content->paths, $credentials ?? $content->session, 'models.reorder', ['ids' => $ids]);
}

/**
 * The IDs of the models in the order `schema.get` lists them.
 *
 * @return list<mixed>
 */
function schemaModelIds(ContentFixture $content): array
{
    $models = json(operation($content->paths, $content->session, 'schema.get'), 'models');

    return array_values(array_map(static fn(mixed $model): mixed => is_array($model) ? $model['id'] ?? null : null, is_array($models) ? $models : []));
}

/**
 * Adds a block model and returns its ID.
 */
function addBlock(ContentFixture $content, string $apiKey): string
{
    return jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => $apiKey, 'kind' => 'block', 'label' => ucfirst($apiKey)]), 'model.id');
}

it('lists models by API name until arranged, then in the order saved in the project file', function (): void {
    $content = ContentFixture::create();
    $quote = addBlock($content, 'quote');
    $gallery = addBlock($content, 'gallery');
    $menu = json(operation($content->paths, $content->session, 'schema.get'), 'navigation');

    // Categories, Home, and News by API name, then the blocks.
    expect(schemaModelIds($content))->toBe([$content->categoryModel, $content->pageModel, $content->newsModel, $gallery, $quote]);

    $answer = reorderModels($content, [$content->newsModel, $content->categoryModel, $content->pageModel]);

    expect($answer->getStatusCode())->toBe(200, (string) $answer->getContent())
        ->and(json($answer, 'ids'))->toBe([$content->newsModel, $content->categoryModel, $content->pageModel])
        ->and(schemaModelIds($content))->toBe([$content->newsModel, $content->categoryModel, $content->pageModel, $gallery, $quote]);

    // Blocks keep their own order; the menu keeps its own too.
    expect(reorderModels($content, [$quote, $gallery])->getStatusCode())->toBe(200)
        ->and(schemaModelIds($content))->toBe([$content->newsModel, $content->categoryModel, $content->pageModel, $quote, $gallery])
        ->and(json(operation($content->paths, $content->session, 'schema.get'), 'navigation'))->toBe($menu);

    $project = json_decode((string) file_get_contents($content->paths->schema('project.json')), true);

    expect(is_array($project) ? $project['modelOrder'] ?? null : null)->toBe([
        'models' => [$content->newsModel, $content->categoryModel, $content->pageModel],
        'blocks' => [$quote, $gallery],
    ])
        ->and(json(operation($content->paths, $content->session, 'schema.status'), 'inSync'))->toBeTrue();

    $log = array_column((array) json(operation($content->paths, $content->session, 'operations.list'), 'entries'), 'operation');
    expect(array_count_values(array_filter($log, is_string(...)))['models.reorder'] ?? 0)->toBe(2);
});

it('puts new models at the end of an arranged list', function (): void {
    $content = ContentFixture::create();
    reorderModels($content, [$content->pageModel, $content->newsModel, $content->categoryModel]);

    $aardvark = jsonText(operation($content->paths, $content->session, 'models.create', ['apiKey' => 'aardvark', 'kind' => 'collection', 'label' => 'Aardvarks']), 'model.id');
    $block = addBlock($content, 'banner');

    expect(schemaModelIds($content))->toBe([$content->pageModel, $content->newsModel, $content->categoryModel, $aardvark, $block])
        ->and((string) file_get_contents($content->paths->schema('project.json')))->toContain($aardvark);
});

it('refuses unknown, missing, and mixed models', function (): void {
    $content = ContentFixture::create();
    $block = addBlock($content, 'quote');
    $all = [$content->newsModel, $content->categoryModel, $content->pageModel];

    foreach ([
        [[...$all, 'm_missing00000'], 'unknown_model'],
        [[$content->newsModel, $content->categoryModel], 'incomplete'],
        [[...$all, $block], 'mixed_kinds'],
        [[], 'invalid'],
        [[$content->newsModel, $content->newsModel], 'invalid'],
        ['news', 'invalid'],
    ] as [$ids, $code]) {
        $answer = reorderModels($content, $ids);

        expect($answer->getStatusCode())->toBe(422)
            ->and(json($answer, 'errors'))->toBe(['ids' => $code]);
    }

    expect(json(operation($content->paths, $content->session, 'models.reorder', []), 'errors'))->toBe(['ids' => 'required'])
        ->and(json(operation($content->paths, $content->session, 'models.reorder', ['ids' => $all, 'kind' => 'models']), 'errors'))->toBe(['kind' => 'unknown'])
        ->and(schemaModelIds($content))->toBe([$content->categoryModel, $content->pageModel, $content->newsModel, $block]);
});

it('lets only those who manage the schema arrange models, while it is open', function (): void {
    $content = ContentFixture::create();
    createUser($content->paths, Role::Editor, 'grace@example.com');
    $editor = signIn($content->paths, 'grace@example.com');

    expect(json(reorderModels($content, [$content->newsModel, $content->categoryModel, $content->pageModel], $editor), 'reason'))->toBe('forbidden');

    $paths = TemporaryInstallation::create(installed: true, environment: Environment::Production, schemaEditing: SchemaEditing::Locked);
    createUser($paths, Role::Developer);
    $response = operation($paths, signIn($paths), 'models.reorder', ['ids' => ['m_missing00000']]);

    expect($response->getStatusCode())->toBe(403)
        ->and(json($response, 'reason'))->toBe('schema_locked');
});
