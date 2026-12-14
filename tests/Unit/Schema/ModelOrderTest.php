<?php

declare(strict_types=1);

use Croon\Schema\CanonicalJson;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\ModelOrder;
use Croon\Schema\Schema;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Schema\SchemaReader;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Validation\ValidationFailed;

/**
 * Collections `alpha`, `bravo`, and `charlie`, and blocks `quote` and
 * `gallery`, with IDs that sort apart from their API names.
 *
 * @return list<Model>
 */
function orderedModels(): array
{
    return [
        new Model('m_charlie00000', 'alpha', ModelKind::Collection, 'Alpha', ''),
        new Model('m_bravo0000000', 'bravo', ModelKind::Collection, 'Bravo', ''),
        new Model('m_alpha0000000', 'charlie', ModelKind::Singleton, 'Charlie', ''),
        new Model('m_quote0000000', 'quote', ModelKind::Block, 'Quote', ''),
        new Model('m_gallery00000', 'gallery', ModelKind::Block, 'Gallery', ''),
    ];
}

/**
 * The API names of the models in the order `schema.get` lists them.
 *
 * @return list<string>
 */
function apiKeysInOrder(Schema $schema): array
{
    return array_map(static fn(Model $model): string => $model->apiKey, $schema->orderedModels());
}

/**
 * The errors `ModelOrder::read()` refuses `$data` with; none when it reads it.
 *
 * @return array<string, string>
 */
function modelOrderErrors(mixed $data): array
{
    try {
        ModelOrder::read($data);
    } catch (ValidationFailed $exception) {
        return $exception->errors;
    }

    return [];
}

it('reads the order of models and of blocks, each optional', function (): void {
    expect(ModelOrder::read(['models' => ['m_bravo0000000'], 'blocks' => []])->toArray())->toBe(['models' => ['m_bravo0000000']])
        ->and(ModelOrder::read([])->isEmpty())->toBeTrue();

    foreach ([
        [null, ['modelOrder' => 'invalid']],
        [['m_bravo0000000'], ['modelOrder' => 'invalid']],
        [['models' => 'm_bravo0000000'], ['models' => 'invalid']],
        [['models' => ['m_bravo0000000', 'm_bravo0000000']], ['models' => 'invalid']],
        [['blocks' => ['quote']], ['blocks' => 'invalid']],
        [['models' => [], 'pages' => []], ['pages' => 'unknown']],
    ] as [$data, $errors]) {
        expect(modelOrderErrors($data))->toBe($errors);
    }
});

it('lists models and blocks in API name order until someone arranges them', function (): void {
    $schema = new Schema(orderedModels());

    expect(apiKeysInOrder($schema))->toBe(['alpha', 'bravo', 'charlie', 'gallery', 'quote'])
        ->and($schema->storedModelOrder())->toBeNull();
});

it('keeps each list apart, completed with the models it leaves out and without the others', function (): void {
    $schema = (new Schema(orderedModels()))->withModelOrder(new ModelOrder(
        ['m_alpha0000000', 'm_quote0000000', 'm_missing00000'],
        ['m_quote0000000'],
    ));

    // A block in the models' list, or a model the schema lacks, is dropped.
    expect(apiKeysInOrder($schema))->toBe(['charlie', 'alpha', 'bravo', 'quote', 'gallery'])
        ->and($schema->storedModelOrder()?->toArray())->toBe(['models' => ['m_alpha0000000'], 'blocks' => ['m_quote0000000']]);
});

it('leaves a list in API name order out of the file and the hash', function (): void {
    $plain = new Schema(orderedModels());
    $arranged = $plain->withModelOrder(new ModelOrder(['m_charlie00000', 'm_bravo0000000', 'm_alpha0000000'], ['m_quote0000000']));

    expect($arranged->storedModelOrder()?->toArray())->toBe(['blocks' => ['m_quote0000000']])
        ->and($arranged->hash())->not->toBe($plain->hash())
        ->and($plain->withModelOrder(new ModelOrder(['m_charlie00000']))->hash())->toBe($plain->hash());
});

it('puts a new model at the end of an arranged list, and keeps a renamed one in place', function (): void {
    $arranged = (new Schema(orderedModels()))->withModelOrder(new ModelOrder(['m_alpha0000000', 'm_bravo0000000', 'm_charlie00000']));
    $added = $arranged->withModel(new Model('m_aardvark0000', 'aardvark', ModelKind::Collection, 'Aardvark', ''));
    $renamed = $added->withModel(new Model('m_alpha0000000', 'zulu', ModelKind::Singleton, 'Zulu', ''));

    expect(apiKeysInOrder($added))->toBe(['charlie', 'bravo', 'alpha', 'aardvark', 'gallery', 'quote'])
        ->and(apiKeysInOrder($renamed))->toBe(['zulu', 'bravo', 'alpha', 'aardvark', 'gallery', 'quote']);
});

it('keeps a list nobody arranged in API name order as models come and change', function (): void {
    $schema = (new Schema(orderedModels()))->withModel(new Model('m_aardvark0000', 'aardvark', ModelKind::Collection, 'Aardvark', ''));

    expect(apiKeysInOrder($schema))->toBe(['aardvark', 'alpha', 'bravo', 'charlie', 'gallery', 'quote'])
        ->and($schema->storedModelOrder())->toBeNull();
});

it('stores the order in project.json and reads it back', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    $files = new SchemaFiles($folder, new SchemaReader(FieldTypes::core()));
    $schema = (new Schema(orderedModels()))->withModelOrder(new ModelOrder(['m_bravo0000000', 'm_alpha0000000', 'm_charlie00000']));

    $files->save(new Schema(), $schema);
    $project = (string) file_get_contents($folder . '/project.json');
    $loaded = $files->load();

    expect(json_decode($project, true))->toMatchArray(['modelOrder' => ['models' => ['m_bravo0000000', 'm_alpha0000000', 'm_charlie00000']]])
        ->and(apiKeysInOrder($loaded))->toBe(['bravo', 'charlie', 'alpha', 'gallery', 'quote'])
        ->and($loaded->hash())->toBe($schema->hash())
        ->and(CanonicalJson::encode($loaded->orderedModels()))->toBe(CanonicalJson::encode($schema->orderedModels()));

    // Models added to the files by hand come last; an invalid order is reported.
    file_put_contents($folder . '/project.json', json_encode(['locales' => ['en'], 'modelOrder' => ['models' => ['m_alpha0000000']]]));
    expect(apiKeysInOrder($files->load()))->toBe(['charlie', 'alpha', 'bravo', 'gallery', 'quote']);

    file_put_contents($folder . '/project.json', json_encode(['locales' => ['en'], 'modelOrder' => ['models' => 'alpha']]));
    expect(static fn(): Schema => $files->load())->toThrow(SchemaInvalid::class);

    try {
        $files->load();
    } catch (SchemaInvalid $exception) {
        expect($exception->errors)->toBe(['project.json: modelOrder.models' => 'invalid']);
    }
});
