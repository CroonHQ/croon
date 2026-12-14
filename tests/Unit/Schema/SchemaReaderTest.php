<?php

declare(strict_types=1);

use Croon\Schema\FieldTypes\BlocksType;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\SchemaReader;
use Croon\Schema\Section;
use Croon\Schema\Validations\Validations;
use Croon\Tests\Support\RatingPackage\PackageType;
use Croon\Validation\ValidationFailed;

/**
 * @param  array<mixed>  $data
 * @return array<string, string>
 */
function readerErrors(array $data): array
{
    return readerResult($data)[1];
}

/**
 * A news model with `title` (text), `body` (long text), and `price` (number),
 * with `$extra` properties replacing or adding to them.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function readerModelData(array $extra = []): array
{
    return array_replace([
        'id' => 'm_news00000000',
        'apiKey' => 'news',
        'kind' => 'collection',
        'label' => 'News',
        'fields' => [
            ['id' => 'f_title0000000', 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title'],
            ['id' => 'f_body00000000', 'apiKey' => 'body', 'type' => 'longText', 'label' => 'Body'],
            ['id' => 'f_price0000000', 'apiKey' => 'price', 'type' => 'number', 'label' => 'Price'],
        ],
    ], $extra);
}

/**
 * @param  array<mixed>  $data
 * @return array{0: Model|null, 1: array<string, string>}
 */
function readerResult(array $data): array
{
    try {
        return [(new SchemaReader(FieldTypes::core()))->model($data), []];
    } catch (ValidationFailed $exception) {
        return [null, $exception->errors];
    }
}

it('reads a model with its fields', function (): void {
    $model = (new SchemaReader(FieldTypes::core()))->model([
        'id' => 'm_news00000000',
        'apiKey' => 'news',
        'kind' => 'collection',
        'label' => ' News ',
        'fields' => [
            ['id' => 'f_title0000000', 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true],
        ],
    ]);

    expect($model->kind)->toBe(ModelKind::Collection)
        ->and($model->label)->toBe('News')
        ->and($model->description)->toBe('')
        ->and($model->fields[0]->toArray())->toBe([
            'id' => 'f_title0000000',
            'apiKey' => 'title',
            'type' => 'text',
            'label' => 'Title',
            'required' => true,
            'localized' => false,
            'default' => null,
            'settings' => [],
            'validations' => [],
            'presentation' => ['help' => '', 'placeholder' => '', 'editor' => 'input', 'width' => 100],
        ]);
});

it('reports every problem with its path', function (): void {
    expect(readerErrors([
        'id' => 'news',
        'apiKey' => 'News',
        'kind' => 'page',
        'label' => '',
        'color' => 'red',
        'fields' => [
            ['id' => 'f_a00000000000', 'apiKey' => 'id', 'type' => 'text', 'label' => 'Id'],
            ['id' => 'f_b00000000000', 'apiKey' => 'status', 'type' => 'select', 'label' => 'Status', 'default' => 'x', 'settings' => ['options' => [['value' => 'draft', 'label' => 'Draft']]]],
        ],
    ]))->toBe([
        'id' => 'invalid',
        'apiKey' => 'invalid',
        'kind' => 'invalid',
        'label' => 'required',
        'color' => 'unknown',
    ]);
});

it('checks fields once the model itself is readable', function (): void {
    expect(readerErrors([
        'id' => 'm_news00000000',
        'apiKey' => 'news',
        'kind' => 'collection',
        'label' => 'News',
        'fields' => [
            ['id' => 'f_a00000000000', 'apiKey' => 'id', 'type' => 'text', 'label' => 'Id'],
            ['id' => 'f_b00000000000', 'apiKey' => 'state', 'type' => 'select', 'label' => 'State', 'default' => 'x', 'settings' => ['options' => [['value' => 'draft', 'label' => 'Draft']]]],
            ['id' => 'f_c00000000000', 'apiKey' => 'author', 'type' => 'relation', 'label' => 'Author', 'default' => '019a8b7c-0000-7000-8000-000000000000', 'settings' => ['models' => ['m_people000000']]],
            ['id' => 'f_d00000000000', 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title', 'settings' => 'long'],
            ['id' => 'f_e00000000000', 'apiKey' => 'title', 'type' => 'colour', 'label' => 'Again'],
        ],
    ]))->toBe([
        'fields.0.apiKey' => 'reserved',
        'fields.1.default' => 'invalid',
        'fields.2.default' => 'invalid',
        'fields.3.settings' => 'invalid',
        'fields.4.type' => 'invalid',
    ]);
});

it('reads validations and presentation, filling in defaults', function (): void {
    $field = (new SchemaReader(FieldTypes::core()))->field([
        'id' => 'f_flag00000000',
        'apiKey' => 'flag',
        'type' => 'boolean',
        'label' => 'Flag',
        'validations' => [],
        'presentation' => ['help' => ' Shown under it ', 'width' => 50],
    ]);

    expect($field->presentation->toArray())->toBe(['help' => 'Shown under it', 'placeholder' => '', 'editor' => 'switch', 'width' => 50])
        ->and($field->validations)->toBe([]);
});

it('refuses presentation the type does not offer', function (array $presentation, array $errors): void {
    expect(readerErrors(readerModelData(['fields' => [
        ['id' => 'f_flag00000000', 'apiKey' => 'flag', 'type' => 'boolean', 'label' => 'Flag', 'presentation' => $presentation],
    ]])))->toBe($errors);
})->with([
    [['editor' => 'dropdown'], ['fields.0.presentation.editor' => 'invalid']],
    [['width' => 40], ['fields.0.presentation.width' => 'invalid']],
    [['placeholder' => str_repeat('a', 201)], ['fields.0.presentation.placeholder' => 'too_long']],
    [['help' => str_repeat('a', 501)], ['fields.0.presentation.help' => 'too_long']],
    [['colour' => 'red'], ['fields.0.presentation.colour' => 'unknown']],
]);

it('checks a default against the field validations', function (): void {
    expect(readerErrors(readerModelData(['fields' => [
        ['id' => 'f_slug00000000', 'apiKey' => 'slug', 'type' => 'text', 'label' => 'Slug', 'default' => 'Not a slug', 'validations' => ['unique' => true, 'pattern' => ['regex' => '^[a-z-]+$']]],
        ['id' => 'f_size00000000', 'apiKey' => 'size', 'type' => 'text', 'label' => 'Size', 'default' => 'xl', 'validations' => ['values' => ['s', 'm']]],
    ]])))->toBe(['fields.0.default' => 'invalid', 'fields.1.default' => 'invalid']);
});

it('reads files written before validations and presentation', function (): void {
    $model = (new SchemaReader(FieldTypes::core()))->file(readerModelData(['fields' => [
        ['id' => 'f_title0000000', 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title', 'help' => 'The headline', 'settings' => ['maxLength' => 255]],
        ['id' => 'f_body00000000', 'apiKey' => 'body', 'type' => 'longText', 'label' => 'Body', 'help' => '', 'settings' => ['maxLength' => null]],
        ['id' => 'f_price0000000', 'apiKey' => 'price', 'type' => 'number', 'label' => 'Price', 'help' => '', 'settings' => ['integer' => true, 'min' => 0, 'max' => null]],
    ]]));

    expect($model->fields[0]->validations)->toBe(['length' => ['max' => 255]])
        ->and($model->fields[0]->presentation->help)->toBe('The headline')
        ->and($model->fields[1]->validations)->toBe([])
        // Long texts written before formats existed are plain text.
        ->and($model->fields[1]->settings)->toBe(['format' => 'plain'])
        ->and($model->fields[2]->settings)->toBe(['integer' => true])
        ->and($model->fields[2]->validations)->toBe(['range' => ['min' => 0]]);
});

it('leaves the settings of a package’s type alone, whatever their names', function (): void {
    $type = new PackageType('acme.level', new BlocksType(), ['range'], ['acme.level']);
    $reader = new SchemaReader(new FieldTypes([...FieldTypes::core()->all(), $type], Validations::core()));
    $model = $reader->file(readerModelData(['fields' => [
        ['id' => 'f_level0000000', 'apiKey' => 'level', 'type' => 'acme.level', 'label' => 'Level', 'settings' => ['models' => ['m_quote0000000'], 'min' => 2, 'max' => 4]],
    ]]));

    expect($model->fields[0]->settings)->toBe(['models' => ['m_quote0000000'], 'min' => 2, 'max' => 4])
        ->and($model->fields[0]->validations)->toBe([]);
});

it('refuses the earlier form outside schema files', function (): void {
    expect(readerErrors(readerModelData(['fields' => [
        ['id' => 'f_title0000000', 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title', 'help' => 'The headline', 'settings' => ['maxLength' => 255]],
        ['id' => 'f_price0000000', 'apiKey' => 'price', 'type' => 'number', 'label' => 'Price', 'settings' => ['min' => 0]],
    ]])))->toBe([
        'fields.0.settings.maxLength' => 'unknown',
        'fields.0.help' => 'unknown',
        'fields.1.settings.min' => 'unknown',
    ]);
});

it('never makes a yes or no required, and starts it at no', function (): void {
    $types = FieldTypes::core();
    $reader = new SchemaReader($types);
    $featured = ['id' => 'f_featured0000', 'apiKey' => 'featured', 'type' => 'boolean', 'label' => 'Featured'];
    $pinned = $reader->field(['id' => 'f_pinned000000', 'apiKey' => 'pinned', 'default' => true] + $featured);

    expect(fn() => $reader->field(['required' => true] + $featured))->toThrow(new ValidationFailed(['required' => 'unsupported']))
        ->and($reader->field($featured)->default)->toBeNull()
        ->and($types->startingValue($reader->field($featured)))->toBeFalse()
        ->and($types->startingValue($pinned))->toBeTrue();
});

it('keeps a yes or no a schema file marks required as written, but needing no value', function (): void {
    $types = FieldTypes::core();
    $model = (new SchemaReader($types))->file(readerModelData(['fields' => [
        ['id' => 'f_featured0000', 'apiKey' => 'featured', 'type' => 'boolean', 'label' => 'Featured', 'required' => true],
        ['id' => 'f_title0000000', 'apiKey' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true],
    ]]));

    // As written, so the schema's hash stays the one installations applied.
    expect($model->fields[0]->required)->toBeTrue()
        ->and($model->fields[0]->default)->toBeNull()
        ->and($types->requires($model->fields[0]))->toBeFalse()
        ->and($types->requires($model->fields[1]))->toBeTrue();
});

it('refuses a default value for a unique field', function (): void {
    expect(readerErrors(readerModelData(['fields' => [
        ['id' => 'f_slug00000000', 'apiKey' => 'slug', 'type' => 'text', 'label' => 'Slug', 'default' => 'home', 'validations' => ['unique' => true]],
    ]])))->toBe(['fields.0.default' => 'unique_default']);
});

it('stores the default of an HTML long text sanitized', function (mixed $default, mixed $stored): void {
    [$model] = readerResult(readerModelData(['fields' => [
        ['id' => 'f_body00000000', 'apiKey' => 'body', 'type' => 'longText', 'label' => 'Body', 'settings' => ['format' => 'html'], 'default' => $default],
    ]]));

    expect($model?->fields[0]->default)->toBe($stored)
        ->and($model?->fields[0]->presentation->editor)->toBe('wysiwyg');
})->with([
    ['<p onclick="x()">Hi <b>there</b></p>', '<p>Hi there</p>'],
    ['<p><br></p>', null],
]);

it('refuses a null layout', function (): void {
    expect(readerErrors(readerModelData(['layout' => null])))->toBe(['layout' => 'invalid'])
        ->and(readerErrors(readerModelData(['layout' => []])))->toBe([]);
});

it('names records after a field that can be a title', function (mixed $titleField, ?string $error): void {
    [$model, $errors] = readerResult(readerModelData(['titleField' => $titleField]));

    expect($errors)->toBe($error === null ? [] : ['titleField' => $error])
        ->and($model?->titleField)->toBe($error === null ? $titleField : null);
})->with([
    ['f_title0000000', null],
    ['f_price0000000', 'invalid'],
    ['f_missing00000', 'unknown_field'],
    [null, 'invalid'],
]);

it('reads a layout and orders the fields by it', function (): void {
    [$model, $errors] = readerResult(readerModelData(['layout' => [
        'f_price0000000',
        ['id' => 's_seo000000000', 'kind' => 'group', 'label' => ' SEO ', 'collapsed' => true, 'items' => []],
        ['id' => 's_content00000', 'kind' => 'tab', 'label' => 'Content', 'items' => [
            'f_body00000000',
            ['id' => 's_author000000', 'kind' => 'group', 'label' => 'Author', 'items' => ['f_title0000000']],
        ]],
        ['id' => 's_empty0000000', 'kind' => 'tab', 'label' => 'Empty'],
    ]]));
    $tab = $model?->layout->items[2];

    expect($errors)->toBe([])
        ->and(array_map(static fn($field): string => $field->apiKey, $model->fields ?? []))->toBe(['price', 'body', 'title'])
        ->and($model?->layout->items[1])->toEqual(new Section('s_seo000000000', Croon\Schema\SectionKind::Group, 'SEO', true))
        ->and($tab instanceof Section ? $tab->items[1] : null)->toBeInstanceOf(Section::class);
});

it('explains what is wrong with a layout', function (array $layout, array $errors): void {
    expect(readerErrors(readerModelData(['layout' => $layout])))->toBe($errors);
})->with([
    'unknown field' => [['f_title0000000', 'f_body00000000', 'f_price0000000', 'f_missing00000', ['id' => 's_a00000000000', 'kind' => 'group', 'label' => 'A']], ['layout.3' => 'unknown_field']],
    'duplicate field' => [['f_title0000000', 'f_body00000000', 'f_price0000000', ['id' => 's_a00000000000', 'kind' => 'group', 'label' => 'A', 'items' => ['f_title0000000']]], ['layout.3.items.0' => 'duplicate']],
    'missing field' => [['f_title0000000', ['id' => 's_a00000000000', 'kind' => 'tab', 'label' => 'A', 'items' => ['f_body00000000']]], ['layout' => 'missing_field']],
    'field after a tab' => [[['id' => 's_a00000000000', 'kind' => 'tab', 'label' => 'A', 'items' => ['f_title0000000', 'f_body00000000']], 'f_price0000000'], ['layout.1' => 'tab_position']],
    'tab in a tab' => [[['id' => 's_a00000000000', 'kind' => 'tab', 'label' => 'A', 'items' => ['f_title0000000', 'f_body00000000', 'f_price0000000', ['id' => 's_b00000000000', 'kind' => 'tab', 'label' => 'B']]]], ['layout.0.items.3' => 'nesting']],
    'group in a group' => [[['id' => 's_a00000000000', 'kind' => 'group', 'label' => 'A', 'items' => ['f_title0000000', 'f_body00000000', 'f_price0000000', ['id' => 's_b00000000000', 'kind' => 'group', 'label' => 'B']]]], ['layout.0.items.3' => 'nesting']],
    'section problems' => [['f_title0000000', 'f_body00000000', 'f_price0000000', ['id' => 'tab', 'kind' => 'tab', 'label' => '', 'collapsed' => false, 'colour' => 'red'], ['kind' => 'panel']], ['layout.3.id' => 'invalid', 'layout.3.label' => 'required', 'layout.3.collapsed' => 'unknown', 'layout.3.colour' => 'unknown', 'layout.4' => 'tab_position', 'layout.4.kind' => 'invalid']],
    'duplicate section' => [['f_title0000000', 'f_body00000000', 'f_price0000000', ['id' => 's_a00000000000', 'kind' => 'group', 'label' => 'A'], ['id' => 's_a00000000000', 'kind' => 'group', 'label' => 'B']], ['layout.4.id' => 'duplicate']],
    'not a list' => [['a' => 'f_title0000000'], ['layout' => 'invalid']],
]);

/**
 * A field of a package's type, as Croon writes it while the package is
 * loaded, with `$extra` properties replacing or adding to it.
 *
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function missingTypeField(array $extra = []): array
{
    return array_replace([
        'id' => 'f_rating000000',
        'apiKey' => 'rating',
        'type' => 'acme.rating',
        'label' => 'Rating',
        'required' => true,
        'localized' => false,
        'default' => 4,
        'settings' => ['max' => 5],
        'validations' => ['acme.even' => true],
        'presentation' => ['help' => 'Out of five.', 'placeholder' => '', 'editor' => 'acme.stars', 'width' => 50, 'prefix' => '>'],
    ], $extra);
}

it('keeps a field whose type is missing as it is written', function (): void {
    $field = missingTypeField();
    $model = (new SchemaReader(FieldTypes::core()))->file(readerModelData(['fields' => [$field], 'titleField' => 'f_rating000000']));

    expect($model->field('f_rating000000')?->toArray())->toBe($field)
        ->and($model->titleField)->toBe('f_rating000000');
});

it('refuses a missing type a person wrote by hand, or a name no type has', function (array $field): void {
    /** @var array<string, mixed> $field */
    expect(readerErrors(readerModelData(['fields' => [missingTypeField($field)]])))->toBe(['fields.0.type' => 'invalid']);
})->with([
    'without an editor' => [['presentation' => ['help' => '']]],
    'a name that is not a type name' => [['type' => 'Acme rating']],
]);

it('checks the shape of a field whose type is missing', function (): void {
    expect(readerErrors(readerModelData(['fields' => [missingTypeField(['settings' => [5], 'validations' => 'even', 'required' => 'yes', 'colour' => 'red'])]])))->toBe([
        'fields.0.required' => 'invalid',
        'fields.0.settings' => 'invalid',
        'fields.0.validations' => 'invalid',
        'fields.0.colour' => 'unknown',
    ]);
});

it('never takes a missing type for a new field', function (): void {
    expect(static fn() => (new SchemaReader(FieldTypes::core()))->field(missingTypeField()))
        ->toThrow(ValidationFailed::class);
});

it('reads a form, which always holds personal data without saying so', function (): void {
    [$form] = readerResult(readerModelData(['kind' => 'form', 'apiKey' => 'contact']));
    [, $errors] = readerResult(readerModelData(['kind' => 'form', 'publicRead' => true, 'publishOnSave' => false, 'newRecordLocales' => 'all', 'incompleteDrafts' => false, 'allLocalesRequired' => false, 'personalData' => true]));

    expect($form?->kind)->toBe(ModelKind::Form)
        ->and($form?->personalData)->toBeTrue()
        ->and($form?->toArray())->not->toHaveKey('personalData')
        ->and($errors)->toBe([
            'publicRead' => 'invalid',
            'newRecordLocales' => 'invalid',
            'publishOnSave' => 'invalid',
            'incompleteDrafts' => 'invalid',
            'allLocalesRequired' => 'invalid',
            'personalData' => 'invalid',
        ])
        ->and(ModelKind::Form->holdsSubmissions())->toBeTrue()
        ->and(ModelKind::Form->holdsContent())->toBeFalse()
        ->and(ModelKind::Singleton->holdsContent())->toBeTrue()
        ->and(ModelKind::Block->holdsContent())->toBeFalse();
});
