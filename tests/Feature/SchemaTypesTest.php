<?php

declare(strict_types=1);

use Croon\Auth\Authenticator;
use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\RatingPackage\RatingPackage;
use Croon\Users\Role;

/**
 * The generated file for a schema with every field type, kept beside a
 * file that uses it (`usage.ts`), which the TypeScript check of the
 * project compiles: the test says the generator still writes this file,
 * and the compiler that the file is sound. After changing the generator
 * on purpose, write it again with
 * `CROON_UPDATE_FIXTURES=1 vendor/bin/pest tests/Feature/SchemaTypesTest.php`.
 */
const SITE_TYPES_FIXTURE = __DIR__ . '/../fixtures/site-types/croon.types.ts';

/**
 * A schema with every field type: blocks with relations at two depths,
 * a model with slugs and a manual order, and a singleton.
 */
function schemaWithEveryFieldType(): ContentFixture
{
    $content = ContentFixture::create();
    $model = static function (string $apiKey, string $kind, string $label) use ($content): string {
        $id = json(operation($content->paths, $content->session, 'models.create', ['apiKey' => $apiKey, 'kind' => $kind, 'label' => $label]), 'model.id');

        return is_string($id) ? $id : throw new LogicException("No model {$apiKey}.");
    };
    $news = $content->newsModel;
    $category = $content->categoryModel;

    $guide = $model('guide', 'collection', 'Guides');
    $content->addField($guide, ['apiKey' => 'name', 'type' => 'text', 'label' => 'Name']);
    $content->addField($guide, ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'localized' => true]);

    $quote = $model('quote', 'block', 'Quote');
    $content->addField($quote, ['apiKey' => 'text', 'type' => 'longText', 'label' => 'Text', 'required' => true]);
    $content->addField($quote, ['apiKey' => 'author', 'type' => 'relation', 'label' => 'Author', 'settings' => ['models' => [$category]]]);

    $columns = $model('columns', 'block', 'Columns');
    $content->addField($columns, ['apiKey' => 'items', 'type' => 'blocks', 'label' => 'Items', 'settings' => ['models' => [$quote]]]);

    $hero = $model('hero', 'block', 'Hero');
    $content->addField($hero, ['apiKey' => 'heading', 'type' => 'text', 'label' => 'Heading */ end']);
    $content->addField($hero, ['apiKey' => 'image', 'type' => 'media', 'label' => 'Image']);
    $content->addField($hero, ['apiKey' => 'cta', 'type' => 'link', 'label' => 'Call to action', 'settings' => ['models' => [$guide, $news]]]);

    foreach ([
        ['apiKey' => 'date', 'type' => 'dateTime', 'label' => 'Date'],
        ['apiKey' => 'state', 'type' => 'select', 'label' => 'State', 'settings' => ['options' => [['value' => 'draft', 'label' => 'Draft'], ['value' => 'in-review', 'label' => 'In review']]]],
        ['apiKey' => 'website', 'type' => 'url', 'label' => 'Website'],
        ['apiKey' => 'contact', 'type' => 'email', 'label' => 'Contact'],
        ['apiKey' => 'related', 'type' => 'relations', 'label' => 'Related', 'settings' => ['models' => [$news, $guide]]],
        ['apiKey' => 'more', 'type' => 'link', 'label' => 'More'],
        ['apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug'],
        ['apiKey' => 'accent', 'type' => 'color', 'label' => 'Accent'],
        ['apiKey' => 'extra', 'type' => 'json', 'label' => 'Extra'],
        ['apiKey' => 'place', 'type' => 'location', 'label' => 'Place'],
        ['apiKey' => 'cover', 'type' => 'media', 'label' => 'Cover'],
        ['apiKey' => 'photos', 'type' => 'gallery', 'label' => 'Photos'],
        ['apiKey' => 'sections', 'type' => 'blocks', 'label' => 'Sections', 'settings' => ['models' => [$hero, $columns, $quote]]],
        ['apiKey' => 'opening', 'type' => 'blocks', 'label' => 'Opening', 'settings' => ['models' => [$hero], 'single' => true]],
        ['apiKey' => 'seo', 'type' => 'seo', 'label' => 'SEO', 'localized' => true],
    ] as $field) {
        $content->addField($news, $field);
    }

    operation($content->paths, $content->session, 'models.update', ['id' => $news, 'defaultOrder' => ['by' => 'manual'], 'description' => "What happens,\nday by day."]);

    return $content;
}

it('writes the types of a schema with every field type', function (): void {
    $content = schemaWithEveryFieldType();
    $response = operation($content->paths, $content->session, 'schema.types');
    $hash = jsonText(operation($content->paths, $content->session, 'schema.get'), 'hash');
    $written = jsonText($response, 'typescript');
    // IDs are made anew for each installation, and the hash with them.
    $portable = str_replace("// Schema: {$hash}", '// Schema: (the hash of the schema)', $written);

    if (getenv('CROON_UPDATE_FIXTURES') === '1') {
        file_put_contents(SITE_TYPES_FIXTURE, $portable);
    }

    expect($response->getStatusCode())->toBe(200)
        ->and(json($response, 'hash'))->toBe($hash)
        ->and(json($response, 'fileName'))->toBe('croon.types.ts')
        ->and($written)->toContain("// Schema: {$hash}\n")
        ->and($portable)->toBe(file_get_contents(SITE_TYPES_FIXTURE));
});

it('writes the same file again for the same schema', function (): void {
    $content = ContentFixture::create();
    $types = static fn(): string => jsonText(operation($content->paths, $content->session, 'schema.types'), 'typescript');

    expect($types())->toBe($types());
});

it('leaves out what a schema without relations has no use for', function (): void {
    $content = ContentFixture::create();
    operation($content->paths, $content->session, 'fields.delete', ['modelId' => $content->newsModel, 'id' => $content->fields['category']]);
    $types = jsonText(operation($content->paths, $content->session, 'schema.types'), 'typescript');

    expect($types)->not->toContain('IncludedFields')
        ->and($types)->not->toContain('Expanded')
        ->and($types)->toContain('export type Blocks = Record<never, never>')
        ->and($types)->toContain("export type Locale = 'ca' | 'en' | 'es'\n");
});

it('declares the types of a package’s field types once, while the package is registered', function (): void {
    testPackages([new RatingPackage()]);
    $content = ContentFixture::create();
    operation($content->paths, $content->session, 'fields.create', ['modelId' => $content->newsModel, 'apiKey' => 'stars', 'type' => 'acme.rating', 'label' => 'Stars']);
    $types = jsonText(operation($content->paths, $content->session, 'schema.types'), 'typescript');

    expect(substr_count($types, 'export type AcmeStars = 1 | 2 | 3 | 4 | 5'))->toBe(1)
        ->and($types)->toContain('stars: AcmeStars | null');

    testPackages([]);

    expect(jsonText(operation($content->paths, $content->session, 'schema.types'), 'typescript'))->not->toContain('AcmeStars');
});

it('serves the types to any signed-in actor and to nobody else', function (): void {
    $content = ContentFixture::create();
    createUser($content->paths, Role::Editor, 'editor@example.com');
    $editor = signIn($content->paths, 'editor@example.com');
    $anonymous = request('POST', '/api/admin/schema.types', $content->paths->root, json: '{}', cookies: [Authenticator::SESSION_COOKIE => 'nobody']);

    expect(operation($content->paths, $editor, 'schema.types')->getStatusCode())->toBe(200)
        ->and($anonymous->getStatusCode())->toBe(401);
});
