<?php

declare(strict_types=1);

use Croon\Schema\Field;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Layout;
use Croon\Schema\Locale;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Presentation;
use Croon\Schema\Schema;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Schema\SchemaReader;
use Croon\Schema\Section;
use Croon\Schema\SectionKind;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Validation\ValidationFailed;

function makeSchemaFiles(string $folder): SchemaFiles
{
    return new SchemaFiles($folder, new SchemaReader(FieldTypes::core()));
}

function sampleNewsModel(string $apiKey = 'news'): Model
{
    return new Model('m_news00000000', $apiKey, ModelKind::Collection, 'News', '', [
        new Field('f_title0000000', 'title', 'text', 'Title', true, true, null, [], ['length' => ['max' => 255]], new Presentation('', '', 'input')),
    ]);
}

it('writes one canonical file per model and reads it back', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    $schema = new Schema([sampleNewsModel()]);

    makeSchemaFiles($folder)->save(new Schema(), $schema);

    expect(file_get_contents($folder . '/models/news.json'))->toBe(<<<'JSON'
        {
            "id": "m_news00000000",
            "apiKey": "news",
            "kind": "collection",
            "label": "News",
            "description": "",
            "publicRead": false,
            "fields": [
                {
                    "id": "f_title0000000",
                    "apiKey": "title",
                    "type": "text",
                    "label": "Title",
                    "required": true,
                    "localized": true,
                    "default": null,
                    "settings": {},
                    "validations": {
                        "length": {
                            "max": 255
                        }
                    },
                    "presentation": {
                        "help": "",
                        "placeholder": "",
                        "editor": "input",
                        "width": 100
                    }
                }
            ]
        }

        JSON)
        ->and(file_get_contents($folder . '/.htaccess'))->toContain('Require all denied')
        ->and(file_get_contents($folder . '/project.json'))->toBe(<<<'JSON'
        {
            "locales": [
                {
                    "code": "en",
                    "name": "English",
                    "status": "public"
                }
            ]
        }

        JSON)
        ->and(makeSchemaFiles($folder)->load()->hash())->toBe($schema->hash());
});

it('renames the file when the model is renamed and removes deleted models', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    $files = makeSchemaFiles($folder);
    $files->save(new Schema(), new Schema([sampleNewsModel()]));

    $files->save(new Schema([sampleNewsModel()]), new Schema([sampleNewsModel('articles')]));
    expect(glob($folder . '/models/*.json'))->toBe([$folder . '/models/articles.json']);

    $files->save(new Schema([sampleNewsModel('articles')]), new Schema());
    expect(glob($folder . '/models/*.json'))->toBe([]);
});

it('reads languages written as bare codes', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    mkdir($folder);
    file_put_contents($folder . '/project.json', '{"locales": ["ca", "en"]}');

    expect(makeSchemaFiles($folder)->load()->locales)->toEqual([new Locale('ca', 'ca'), new Locale('en', 'en')]);
});

it('reads the format project.json may name, without writing or hashing it', function (): void {
    $files = makeSchemaFiles('/nowhere');
    $schema = $files->parse(['project.json' => '{"format": 1, "locales": ["en"]}']);

    expect($schema->hash())->toBe($files->parse(['project.json' => '{"locales": ["en"]}'])->hash())
        ->and(SchemaFiles::encodeProject($schema))->not->toContain('format');
});

it('refuses a format it does not read, and a newer one before reading anything else', function (string $format, array $errors): void {
    $found = [];

    try {
        makeSchemaFiles('/nowhere')->parse(['project.json' => sprintf('{"format": %s, "locales": ["en"]}', $format), 'models/broken.json' => '{']);
    } catch (SchemaInvalid $exception) {
        $found = $exception->errors;
    }

    expect($found)->toBe($errors);
})->with([
    'a newer one' => ['2', ['project.json: format' => 'newer_format']],
    'none there ever was' => ['0', ['project.json: format' => 'invalid', 'models/broken.json' => 'invalid_json']],
    'text' => ['"1"', ['project.json: format' => 'invalid', 'models/broken.json' => 'invalid_json']],
    'null' => ['null', ['project.json: format' => 'invalid', 'models/broken.json' => 'invalid_json']],
]);

it('hashes the structure, not the order models were added in', function (): void {
    $people = new Model('m_people000000', 'people', ModelKind::Collection, 'People', '');

    expect((new Schema([sampleNewsModel(), $people]))->hash())->toBe((new Schema([$people, sampleNewsModel()]))->hash())
        ->and((new Schema([sampleNewsModel()]))->hash())->not->toBe((new Schema([sampleNewsModel('articles')]))->hash());
});

it('refuses a second model with the same API name', function (): void {
    $copy = new Model('m_copy00000000', 'news', ModelKind::Singleton, 'Copy', '');

    expect(fn() => (new Schema([sampleNewsModel()]))->withModel($copy))->toThrow(ValidationFailed::class);
});

it('reports broken files with their path', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    mkdir($folder . '/models', recursive: true);
    file_put_contents($folder . '/models/broken.json', '{');
    file_put_contents($folder . '/models/wrongName.json', SchemaFiles::encode(sampleNewsModel()));
    file_put_contents($folder . '/models/links.json', json_encode([
        'id' => 'm_links0000000',
        'apiKey' => 'links',
        'kind' => 'collection',
        'label' => 'Links',
        'fields' => [
            ['id' => 'f_target000000', 'apiKey' => 'target', 'type' => 'relation', 'label' => 'Target', 'settings' => ['models' => ['m_missing00000']]],
            ['id' => 'f_body00000000', 'apiKey' => 'body', 'type' => 'longText', 'label' => 'Body', 'condition' => ['field' => 'f_missing00000', 'values' => [true]]],
            ['id' => 'f_slug00000000', 'apiKey' => 'slug', 'type' => 'slug', 'label' => 'Slug', 'settings' => ['source' => 'f_body00000000']],
            ['id' => 'f_summary00000', 'apiKey' => 'summary', 'type' => 'text', 'label' => 'Summary', 'generation' => ['fields' => ['f_missing00000'], 'instruction' => 'Sum it up']],
        ],
    ], JSON_THROW_ON_ERROR));

    try {
        makeSchemaFiles($folder)->load();
        $errors = [];
    } catch (SchemaInvalid $exception) {
        $errors = $exception->errors;
    }

    expect($errors)->toBe([
        'models/broken.json' => 'invalid_json',
        'models/wrongName.json: apiKey' => 'file_name_mismatch',
        'models/links.json: fields.0.settings' => 'invalid_reference',
        'models/links.json: fields.2.settings.source' => 'invalid_reference',
        'models/links.json: fields.1.condition.field' => 'invalid_reference',
        'models/links.json: fields.3.generation.fields.0' => 'invalid_reference',
    ]);
});

it('gives the line of each error in its file', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    mkdir($folder . '/models', recursive: true);
    $model = (array) json_decode(SchemaFiles::encode(sampleNewsModel()), true, 64, JSON_THROW_ON_ERROR);
    $model['layout'] = ['f_missing00000'];
    $json = json_encode($model, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    file_put_contents($folder . '/models/news.json', $json);
    file_put_contents($folder . '/models/broken.json', '{');

    try {
        makeSchemaFiles($folder)->load();
        $exception = null;
    } catch (SchemaInvalid $caught) {
        $exception = $caught;
    }

    $line = array_search('    "layout": [', explode("\n", $json), true) + 2;

    expect($exception?->errors)->toBe([
        'models/broken.json' => 'invalid_json',
        'models/news.json: layout.0' => 'unknown_field',
    ])->and($exception?->lines)->toBe(['models/news.json: layout.0' => $line]);
});

it('renames a model whose API name only changes in letter case', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    $files = makeSchemaFiles($folder);
    $files->save(new Schema(), new Schema([sampleNewsModel('newsItem')]));

    $files->save(new Schema([sampleNewsModel('newsItem')]), new Schema([sampleNewsModel('newsitem')]));

    expect(array_map(basename(...), glob($folder . '/models/*.json') ?: []))->toBe(['newsitem.json'])
        ->and($files->load()->models()[0]->apiKey ?? null)->toBe('newsitem');
});

it('refuses API names that differ only in letter case', function (): void {
    $other = new Model('m_other0000000', 'nEWS', ModelKind::Collection, 'Other', '');

    expect(fn() => (new Schema([sampleNewsModel()]))->withModel($other))->toThrow(ValidationFailed::class)
        ->and(fn() => sampleNewsModel()->withField(new Field('f_other0000000', 'Title', 'text', 'Other', false, false, null, [], [], new Presentation('', '', 'input'))))
        ->toThrow(ValidationFailed::class);
});

it('refuses two files with the same model ID', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    mkdir($folder . '/models', recursive: true);
    file_put_contents($folder . '/models/news.json', SchemaFiles::encode(sampleNewsModel()));
    file_put_contents($folder . '/models/articles.json', SchemaFiles::encode(sampleNewsModel('articles')));

    expect(fn() => makeSchemaFiles($folder)->load())->toThrow(SchemaInvalid::class);
});

it('writes floats the same way whatever the server precision', function (): void {
    $model = new Model('m_price0000000', 'price', ModelKind::Collection, 'Price', '', [
        new Field('f_amount000000', 'amount', 'number', 'Amount', false, false, 0.1, ['integer' => false], ['range' => ['min' => 0.1]], new Presentation('', '', 'input')),
    ]);
    $previous = ini_get('serialize_precision');
    ini_set('serialize_precision', '17');

    try {
        $json = SchemaFiles::encode($model);
    } finally {
        ini_set('serialize_precision', $previous === false ? '-1' : $previous);
    }

    expect($json)->toContain('"default": 0.1,')
        ->and(str_contains($json, '0.10000000000000001'))->toBeFalse();
});

it('writes the record title and the layout, with fields in layout order', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    $field = static fn(string $id, string $apiKey): Field => new Field($id, $apiKey, 'text', ucfirst($apiKey), false, false, null, [], [], new Presentation('', '', 'input'));
    $model = new Model(
        'm_page00000000',
        'page',
        ModelKind::Collection,
        'Pages',
        '',
        [$field('f_body00000000', 'body'), $field('f_title0000000', 'title'), $field('f_seo000000000', 'seo')],
        titleField: 'f_title0000000',
        layout: new Layout([
            'f_title0000000',
            new Section('s_seo000000000', SectionKind::Group, 'SEO', true, ['f_seo000000000']),
            new Section('s_content00000', SectionKind::Tab, 'Content', items: ['f_body00000000']),
        ]),
    );

    makeSchemaFiles($folder)->save(new Schema(), new Schema([$model]));
    $json = json_decode((string) file_get_contents($folder . '/models/page.json'), true);

    expect(is_array($json) ? array_keys($json) : [])->toBe(['id', 'apiKey', 'kind', 'label', 'description', 'publicRead', 'titleField', 'fields', 'layout'])
        ->and(array_column(is_array($json) && is_array($json['fields']) ? $json['fields'] : [], 'apiKey'))->toBe(['title', 'seo', 'body'])
        ->and(is_array($json) ? $json['layout'] : null)->toBe([
            'f_title0000000',
            ['id' => 's_seo000000000', 'kind' => 'group', 'label' => 'SEO', 'collapsed' => true, 'items' => ['f_seo000000000']],
            ['id' => 's_content00000', 'kind' => 'tab', 'label' => 'Content', 'items' => ['f_body00000000']],
        ])
        ->and(makeSchemaFiles($folder)->load()->hash())->toBe((new Schema([$model]))->hash());
});

it('leaves out a layout without tabs or groups', function (): void {
    $model = sampleNewsModel();
    $flat = new Model($model->id, $model->apiKey, $model->kind, $model->label, '', $model->fields, layout: new Layout(['f_title0000000']));

    expect(SchemaFiles::encode($flat))->toBe(SchemaFiles::encode($model))
        ->and(SchemaFiles::encode($flat))->not->toContain('"layout"');
});

it('reads model files written before validations and presentation', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    mkdir($folder . '/models', recursive: true);
    file_put_contents($folder . '/models/news.json', json_encode([
        'id' => 'm_news00000000',
        'apiKey' => 'news',
        'kind' => 'collection',
        'label' => 'News',
        'description' => '',
        'fields' => [['id' => 'f_title0000000', 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title', 'help' => 'Short', 'required' => true, 'localized' => false, 'default' => null, 'settings' => ['maxLength' => 255]]],
    ], JSON_THROW_ON_ERROR));

    $field = makeSchemaFiles($folder)->load()->models()[0]->fields[0] ?? null;

    expect($field?->validations)->toBe(['length' => ['max' => 255]])
        ->and($field?->presentation->help)->toBe('Short');
});

it('reads the folder as texts by path and parses them as load does', function (): void {
    $folder = TemporaryInstallation::create()->schema();
    $files = makeSchemaFiles($folder);
    $pages = new Model('m_pages0000000', 'pages', ModelKind::Collection, 'Pages', '');
    $schema = new Schema([sampleNewsModel(), $pages], [new Locale('ca', 'Català'), new Locale('en', 'English')]);
    $files->save(new Schema(), $schema);

    expect(array_keys($files->read()))->toBe(['project.json', 'models/news.json', 'models/pages.json'])
        ->and($files->parse($files->read())->hash())->toBe($files->load()->hash())
        ->and($files->read())->toBe(SchemaFiles::filesOf($schema));
});

it('parses the files written for a schema back to the same hash', function (): void {
    $files = makeSchemaFiles(TemporaryInstallation::create()->schema());
    $schema = new Schema([sampleNewsModel()], [new Locale('en', 'English'), new Locale('ca', 'Català')]);

    expect($files->parse(SchemaFiles::filesOf($schema))->hash())->toBe($schema->hash())
        ->and($files->parse([])->hash())->toBe((new Schema())->hash());
});

it('checks parsed texts as it checks the folder', function (): void {
    $files = makeSchemaFiles(TemporaryInstallation::create()->schema());

    expect(fn() => $files->parse(['models/news.json' => '{', 'notes.txt' => 'ignored']))
        ->toThrow(SchemaInvalid::class, 'models/news.json (invalid_json)');
});
