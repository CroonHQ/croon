<?php

declare(strict_types=1);

use Croon\Schema\Conversions\ConversionPlan;
use Croon\Schema\Conversions\ConversionPlanner;
use Croon\Schema\Conversions\ConversionTarget;
use Croon\Schema\Conversions\Converters;
use Croon\Schema\Conversions\HtmlText;
use Croon\Schema\Conversions\RecordModels;
use Croon\Schema\Conversions\ValueOutcome;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\Schema;
use Croon\Schema\SchemaReader;
use Croon\Validation\ValidationFailed;

const CONVERSION_MODEL = 'm_conversion1a';

const CONVERSION_TARGET_MODEL = 'm_conversion2b';

/**
 * Records of the target model and of another model, for relations.
 */
function conversionRecords(): RecordModels
{
    return new class implements RecordModels {
        public function modelsOf(array $recordIds): array
        {
            $models = [
                '019a0000-0000-7000-8000-000000000001' => CONVERSION_TARGET_MODEL,
                '019a0000-0000-7000-8000-000000000002' => CONVERSION_TARGET_MODEL,
                '019a0000-0000-7000-8000-000000000003' => CONVERSION_MODEL,
            ];

            return array_intersect_key($models, array_flip($recordIds));
        }
    };
}

/**
 * Errors of a conversion the planner refuses.
 *
 * @param  array<mixed>  $field
 * @param  array<mixed>  $settings
 * @return array<string, string>
 */
function conversionErrors(array $field, string $type, array $settings): array
{
    try {
        conversionPlan($field, $type, $settings);
    } catch (ValidationFailed $exception) {
        return $exception->errors;
    }

    return [];
}

/**
 * A model holding `$field` (with ID `f_converted01a`) and `$others`, read as
 * a schema file would be.
 *
 * @param  array<mixed>  $field
 * @param  list<array<string, mixed>>  $others
 */
function conversionSchema(array $field, array $others = [], ?string $titleField = null): Schema
{
    $reader = new SchemaReader(FieldTypes::core());
    $model = $reader->model(array_filter([
        'id' => CONVERSION_MODEL,
        'apiKey' => 'posts',
        'kind' => 'collection',
        'label' => 'Posts',
        'titleField' => $titleField,
        'fields' => [['id' => 'f_converted01a', 'apiKey' => 'subject', 'label' => 'Subject'] + $field, ...$others],
    ], static fn(mixed $value): bool => $value !== null));

    return new Schema([$model, new Model(CONVERSION_TARGET_MODEL, 'authors', Croon\Schema\ModelKind::Collection, 'Authors', '')]);
}

/**
 * @param  array<mixed>  $field
 * @param  array<mixed>  $settings
 * @param  list<array<string, mixed>>  $others
 */
function conversionPlan(array $field, string $type, array $settings = [], array $others = [], ?string $titleField = null): ConversionPlan
{
    $schema = conversionSchema($field, $others, $titleField);
    $model = $schema->model(CONVERSION_MODEL) ?? throw new LogicException('No model.');
    $types = FieldTypes::core();

    return (new ConversionPlanner($types, Converters::core($types)))->plan($schema, $model, $model->fields[0], $type, $settings, conversionRecords());
}

/**
 * The converted value and its outcome.
 *
 * @param  array<mixed>  $field
 * @param  array<mixed>  $settings
 * @return array{0: mixed, 1: string}
 */
function converted(array $field, string $type, array $settings, mixed $value): array
{
    $result = conversionPlan($field, $type, $settings)->convertValue($value, conversionRecords());

    return [$result->value, $result->outcome->value];
}

it('offers each field the conversions of its type', function (array $field, array $targets): void {
    $types = FieldTypes::core();
    $model = conversionSchema($field)->model(CONVERSION_MODEL);
    $offered = (new ConversionPlanner($types, Converters::core($types)))->targets($model?->fields[0] ?? throw new LogicException('No field.'));

    expect(array_map(static fn(ConversionTarget $target): array => $target->jsonSerialize()['type'] === 'longText' ? ['longText', $target->settings['format']] : [$target->type, $target->settings], $offered))
        ->toBe($targets);
})->with([
    'text' => [['type' => 'text'], [['email', []], ['url', []], ['slug', []], ['longText', 'plain'], ['longText', 'markdown'], ['longText', 'html']]],
    'plain' => [['type' => 'longText'], [['text', []], ['longText', 'markdown'], ['longText', 'html']]],
    'markdown' => [['type' => 'longText', 'settings' => ['format' => 'markdown']], [['text', []], ['longText', 'plain']]],
    'html' => [['type' => 'longText', 'settings' => ['format' => 'html']], [['text', []], ['longText', 'plain'], ['longText', 'html']]],
    'slug' => [['type' => 'slug'], [['text', []]]],
    'select' => [['type' => 'select', 'settings' => ['options' => [['value' => 'a', 'label' => 'A']]]], [['multiSelect', []]]],
    'date' => [['type' => 'dateTime', 'settings' => ['includeTime' => false]], [['dateTime', ['includeTime' => true]]]],
    'decimal' => [['type' => 'number'], [['number', ['integer' => true]]]],
    'boolean' => [['type' => 'boolean'], []],
]);

it('refuses conversions it does not offer and invalid target settings', function (): void {
    expect(conversionErrors(['type' => 'longText', 'settings' => ['format' => 'markdown']], 'longText', ['format' => 'html']))->toBe(['type' => 'not_convertible'])
        ->and(conversionErrors(['type' => 'select', 'settings' => ['options' => [['value' => 'a', 'label' => 'A']]]], 'multiSelect', []))->toBe(['settings.options' => 'required'])
        ->and(conversionErrors(['type' => 'relation', 'settings' => ['models' => [CONVERSION_TARGET_MODEL]]], 'relations', ['models' => ['m_nowhere0001a']]))->toBe(['settings' => 'invalid_reference'])
        ->and(conversionErrors(['type' => 'text'], 'color', []))->toBe(['type' => 'not_convertible'])
        ->and(conversionErrors(['type' => 'text'], 'nothing', []))->toBe(['type' => 'invalid']);
});

/**
 * Conversions between text and long text: field, target type and settings,
 * value, expected value, and outcome.
 *
 * @return array<string, array{0: array<mixed>, 1: string, 2: array<mixed>, 3: mixed, 4: mixed, 5: string}>
 */
function textConversionCases(): array
{
    return [
        'text to plain' => [['type' => 'text'], 'longText', ['format' => 'plain'], 'Hello & bye', 'Hello & bye', 'kept'],
        'text to markdown' => [['type' => 'text'], 'longText', ['format' => 'markdown'], '**Hi**', '**Hi**', 'kept'],
        'text to html, escaped' => [['type' => 'text'], 'longText', ['format' => 'html'], 'A <b>bold</b> & claim', '<p>A &lt;b&gt;bold&lt;/b&gt; &amp; claim</p>', 'kept'],
        'plain to text' => [['type' => 'longText'], 'text', [], "First line\n\nsecond  line\n", 'First line second  line', 'changed'],
        'plain to text, one line' => [['type' => 'longText'], 'text', [], 'One line', 'One line', 'kept'],
        'plain to text, too long' => [['type' => 'longText'], 'text', [], str_repeat('a', 10_005), str_repeat('a', 10_000), 'changed'],
        'markdown to text' => [['type' => 'longText', 'settings' => ['format' => 'markdown']], 'text', [], "# Title\nBody", '# Title Body', 'changed'],
        'plain to markdown' => [['type' => 'longText'], 'longText', ['format' => 'markdown'], "a\n\n*b*", "a\n\n*b*", 'kept'],
        'markdown to plain' => [['type' => 'longText', 'settings' => ['format' => 'markdown']], 'longText', ['format' => 'plain'], '*b*', '*b*', 'kept'],
        'plain to html' => [['type' => 'longText'], 'longText', ['format' => 'html'], "One\ntwo <3\n\nThree", '<p>One<br />two &lt;3</p><p>Three</p>', 'kept'],
        'html to plain' => [['type' => 'longText', 'settings' => ['format' => 'html']], 'longText', ['format' => 'plain'], '<p>One<br />two &amp; more</p><p>Three</p>', "One\ntwo & more\n\nThree", 'kept'],
        'html to plain, formatting lost' => [['type' => 'longText', 'settings' => ['format' => 'html']], 'longText', ['format' => 'plain'], '<h2>Title</h2><p>Some <strong>bold</strong> text</p><ul><li>one</li><li>two</li></ul>', "Title\n\nSome bold text\n\none\ntwo", 'changed'],
        'html to text' => [['type' => 'longText', 'settings' => ['format' => 'html']], 'text', [], '<p>Just &#34;this&#34; &amp; that</p>', 'Just "this" & that', 'kept'],
        'html to text, paragraphs joined' => [['type' => 'longText', 'settings' => ['format' => 'html']], 'text', [], '<p>One</p><p><em>Two</em></p>', 'One Two', 'changed'],
        'html to another toolbar' => [['type' => 'longText', 'settings' => ['format' => 'html']], 'longText', ['format' => 'html', 'toolbar' => ['italic']], '<p><strong>Bold</strong> and <em>italic</em></p>', '<p>Bold and <em>italic</em></p>', 'changed'],
        'html to the same toolbar' => [['type' => 'longText', 'settings' => ['format' => 'html']], 'longText', ['format' => 'html'], '<p><strong>Bold</strong></p>', '<p><strong>Bold</strong></p>', 'kept'],
        'empty html' => [['type' => 'longText', 'settings' => ['format' => 'html']], 'longText', ['format' => 'plain'], '<p><br /></p>', null, 'cleared'],
    ];
}

/**
 * Conversions between single-line types.
 *
 * @return array<string, array{0: array<mixed>, 1: string, 2: array<mixed>, 3: mixed, 4: mixed, 5: string}>
 */
function lineConversionCases(): array
{
    return [
        'text to slug' => [['type' => 'text'], 'slug', [], 'Hello, Món! Straße', 'hello-mon-strasse', 'changed'],
        'text to slug, already one' => [['type' => 'text'], 'slug', [], 'hello-world', 'hello-world', 'kept'],
        'text to slug, nothing left' => [['type' => 'text'], 'slug', [], '¡¿?!', null, 'cleared'],
        'slug to text' => [['type' => 'slug'], 'text', [], 'hello-world', 'hello-world', 'kept'],
        'text to email' => [['type' => 'text'], 'email', [], 'ada@example.com', 'ada@example.com', 'kept'],
        'text to email, invalid' => [['type' => 'text'], 'email', [], 'Ada Lovelace', null, 'cleared'],
        'text to url' => [['type' => 'text'], 'url', [], 'https://example.com/a', 'https://example.com/a', 'kept'],
        'url to email' => [['type' => 'url'], 'email', [], 'https://example.com', null, 'cleared'],
        'email to text' => [['type' => 'email'], 'text', [], 'ada@example.com', 'ada@example.com', 'kept'],
    ];
}

/**
 * Conversions of choices, relations, dates, and numbers.
 *
 * @return array<string, array{0: array<mixed>, 1: string, 2: array<mixed>, 3: mixed, 4: mixed, 5: string}>
 */
function otherConversionCases(): array
{
    $options = ['options' => [['value' => 'red', 'label' => 'Red'], ['value' => 'blue', 'label' => 'Blue']]];
    $fewer = ['options' => [['value' => 'blue', 'label' => 'Blue']]];
    $models = ['models' => [CONVERSION_TARGET_MODEL]];
    [$first, $second, $other] = ['019a0000-0000-7000-8000-000000000001', '019a0000-0000-7000-8000-000000000002', '019a0000-0000-7000-8000-000000000003'];

    return [
        'one option to several' => [['type' => 'select', 'settings' => $options], 'multiSelect', $options, 'red', ['red'], 'kept'],
        'option the target lacks' => [['type' => 'select', 'settings' => $options], 'multiSelect', $fewer, 'red', null, 'cleared'],
        'several options to one' => [['type' => 'multiSelect', 'settings' => $options], 'select', $options, ['blue', 'red'], 'blue', 'changed'],
        'a single option to one' => [['type' => 'multiSelect', 'settings' => $options], 'select', $options, ['red'], 'red', 'kept'],
        'several options, some lacking' => [['type' => 'multiSelect', 'settings' => $options], 'select', $fewer, ['red', 'blue'], 'blue', 'changed'],
        'one record to several' => [['type' => 'relation', 'settings' => $models], 'relations', $models, $first, [$first], 'kept'],
        'a record of another model' => [['type' => 'relation', 'settings' => ['models' => [CONVERSION_MODEL]]], 'relations', $models, $other, null, 'cleared'],
        'several records to one' => [['type' => 'relations', 'settings' => $models], 'relation', $models, [$second, $first], $second, 'changed'],
        'records, some of other models' => [['type' => 'relations', 'settings' => ['models' => [CONVERSION_MODEL, CONVERSION_TARGET_MODEL]]], 'relation', ['models' => [CONVERSION_TARGET_MODEL]], [$other, $first], $first, 'changed'],
        'records, all of other models' => [['type' => 'relations', 'settings' => ['models' => [CONVERSION_MODEL]]], 'relation', ['models' => [CONVERSION_TARGET_MODEL]], [$other], null, 'cleared'],
        'date and time to date' => [['type' => 'dateTime'], 'dateTime', ['includeTime' => false], '2026-11-14T09:30:00Z', '2026-11-14', 'changed'],
        'midnight to date' => [['type' => 'dateTime'], 'dateTime', ['includeTime' => false], '2026-11-14T00:00:00Z', '2026-11-14', 'kept'],
        'date to date and time' => [['type' => 'dateTime', 'settings' => ['includeTime' => false]], 'dateTime', ['includeTime' => true], '2026-11-14', '2026-11-14T00:00:00Z', 'kept'],
        'integer to decimal' => [['type' => 'number', 'settings' => ['integer' => true]], 'number', ['integer' => false], 3, 3, 'kept'],
        'decimal to integer' => [['type' => 'number'], 'number', ['integer' => true], 2.5, 3, 'changed'],
        'negative half' => [['type' => 'number'], 'number', ['integer' => true], -2.5, -3, 'changed'],
        'whole decimal' => [['type' => 'number'], 'number', ['integer' => true], 4.0, 4, 'kept'],
        'too large' => [['type' => 'number'], 'number', ['integer' => true], 1e300, null, 'cleared'],
    ];
}

it('converts text and long text', function (array $field, string $type, array $settings, mixed $value, mixed $expected, string $outcome): void {
    expect(converted($field, $type, $settings, $value))->toBe([$expected, $outcome]);
})->with(textConversionCases());

it('converts between single-line types', function (array $field, string $type, array $settings, mixed $value, mixed $expected, string $outcome): void {
    expect(converted($field, $type, $settings, $value))->toBe([$expected, $outcome]);
})->with(lineConversionCases());

it('converts choices, relations, dates, and numbers', function (array $field, string $type, array $settings, mixed $value, mixed $expected, string $outcome): void {
    expect(converted($field, $type, $settings, $value))->toBe([$expected, $outcome]);
})->with(otherConversionCases());

it('converts a converted value to itself', function (array $field, string $type, array $settings, mixed $value, mixed $expected): void {
    expect(converted($field, $type, $settings, $expected)[0])->toBe($expected);
})->with(array_filter([...textConversionCases(), ...lineConversionCases(), ...otherConversionCases()], static fn(array $case): bool => $case[4] !== null));

it('turns translation on or off again without changing a value twice', function (): void {
    $types = FieldTypes::core();
    $planner = new ConversionPlanner($types, Converters::core($types));
    $translated = conversionSchema(['type' => 'text', 'localized' => true]);
    $shared = conversionSchema(['type' => 'multiSelect', 'settings' => ['options' => [['value' => 'a', 'label' => 'A']]]]);
    $model = static fn(Schema $schema): Model => $schema->model(CONVERSION_MODEL) ?? throw new LogicException('No model.');
    $off = $planner->planTranslation($translated, $model($translated), $model($translated)->fields[0], false, null, false);
    $on = $planner->planTranslation($shared, $model($shared), $model($shared)->fields[0], true, null, true);

    expect($off->convertStored(['en' => 'Hello'], conversionRecords(), ['en'])->stored)->toBe('Hello')
        ->and($off->convertStored('Hello', conversionRecords(), ['en'])->stored)->toBe('Hello')
        ->and($off->convertStored('Hello', conversionRecords(), ['en'])->outcome)->toBe(ValueOutcome::Kept)
        ->and($on->convertStored(['a'], conversionRecords(), ['en'])->stored)->toBe(['en' => ['a']])
        ->and($on->convertStored(['en' => ['a']], conversionRecords(), ['en'])->stored)->toBe(['en' => ['a']]);
});

it('converts every language of a translated field', function (): void {
    $plan = conversionPlan(['type' => 'text', 'localized' => true], 'slug');
    $result = $plan->convertStored(['ca' => 'Bon dia', 'en' => 'good-morning', 'es' => '...'], conversionRecords(), ['en']);

    expect($result->stored)->toBe(['ca' => 'bon-dia', 'en' => 'good-morning'])
        ->and($result->outcome)->toBe(ValueOutcome::Cleared)
        ->and($plan->convertStored(null, conversionRecords(), ['en'])->outcome)->toBeNull();
});

it('keeps what the target supports and adjusts the rest', function (): void {
    $plan = conversionPlan(
        [
            'type' => 'text',
            'required' => true,
            'validations' => ['unique' => true, 'length' => ['max' => 80], 'pattern' => ['regex' => '^[A-Z]', 'description' => 'Capital']],
            'presentation' => ['help' => 'Shown in lists', 'placeholder' => 'Title', 'editor' => 'input', 'width' => 50],
        ],
        'slug',
        others: [['id' => 'f_otherslug01a', 'apiKey' => 'path', 'label' => 'Path', 'type' => 'slug', 'settings' => ['source' => 'f_converted01a']]],
        titleField: 'f_converted01a',
    );

    expect($plan->to->toArray())->toBe([
        'id' => 'f_converted01a',
        'apiKey' => 'subject',
        'type' => 'slug',
        'label' => 'Subject',
        'required' => true,
        'localized' => false,
        'default' => null,
        'settings' => [],
        'validations' => ['unique' => true, 'length' => ['max' => 80]],
        'presentation' => ['help' => 'Shown in lists', 'placeholder' => 'Title', 'editor' => 'input', 'width' => 50],
    ])
        ->and($plan->adjustments)->toBe([
            'validations' => ['pattern'],
            'editor' => null,
            'default' => null,
            'titleField' => true,
            'references' => [['field' => 'f_otherslug01a', 'setting' => 'source']],
        ])
        ->and($plan->model->titleField)->toBeNull()
        ->and($plan->model->field('f_otherslug01a')?->settings)->toBe([]);
});

it('converts the default value and falls back to an editor the target offers', function (): void {
    $options = ['options' => [['value' => 'red', 'label' => 'Red'], ['value' => 'blue', 'label' => 'Blue']]];
    $select = conversionPlan(['type' => 'select', 'settings' => $options, 'default' => 'blue', 'presentation' => ['editor' => 'radios']], 'multiSelect', $options);
    $slug = conversionPlan(['type' => 'text', 'default' => 'Hello World'], 'slug');
    $relation = conversionPlan(['type' => 'text', 'default' => 'not an address'], 'email');

    expect([$select->to->default, $select->adjustments['default'], $select->adjustments['editor']])
        ->toBe([['blue'], 'kept', ['from' => 'radios', 'to' => 'checkboxes']])
        ->and([$slug->to->default, $slug->adjustments['default']])->toBe(['hello-world', 'changed'])
        ->and([$relation->to->default, $relation->adjustments['default']])->toBe([null, 'cleared']);
});

it('drops a slug\'s prefix when it becomes another type', function (): void {
    $plan = conversionPlan(['type' => 'slug', 'presentation' => ['prefix' => 'products/', 'help' => 'The address']], 'text');

    expect($plan->to->presentation->prefix)->toBe('')
        ->and($plan->to->presentation->help)->toBe('The address')
        ->and($plan->to->toArray()['presentation'])->not->toHaveKey('prefix');
});

it('turns HTML into text and back', function (): void {
    expect(HtmlText::toPlain('<h2>A</h2><p>b <a href="/x">c</a><br>d</p><pre>e  f</pre>'))->toBe("A\n\nb c\nd\n\ne  f")
        ->and(HtmlText::fromPlain("a\r\nb\n \nc"))->toBe('<p>a<br>b</p><p>c</p>');
});

it('clears the default order and SEO fallbacks a converted field no longer fits', function (): void {
    $types = FieldTypes::core();
    $model = (new SchemaReader($types))->model([
        'id' => CONVERSION_MODEL,
        'apiKey' => 'posts',
        'kind' => 'collection',
        'label' => 'Posts',
        'fields' => [['id' => 'f_converted01a', 'apiKey' => 'subject', 'label' => 'Subject', 'type' => 'text']],
        'defaultOrder' => ['by' => 'f_converted01a', 'direction' => 'asc'],
        'seoFallbacks' => ['title' => 'f_converted01a', 'description' => 'f_converted01a'],
    ]);
    $schema = new Schema([$model]);
    $planner = new ConversionPlanner($types, Converters::core($types));
    $plain = $planner->plan($schema, $model, $model->fields[0], 'longText', ['format' => 'plain'], conversionRecords());
    $markdown = $planner->plan($schema, $model, $model->fields[0], 'longText', ['format' => 'markdown'], conversionRecords());

    // A plain long text still describes a page; it neither sorts nor names one.
    expect($plain->model->defaultOrder)->toBeNull()
        ->and($plain->model->seoFallbacks?->toArray())->toBe(['title' => null, 'description' => 'f_converted01a', 'image' => null])
        ->and($markdown->model->seoFallbacks)->toBeNull();
});

it('removes the conditions naming the converted field and keeps its own', function (): void {
    $plan = conversionPlan(['type' => 'text', 'condition' => ['field' => 'f_switch000000', 'values' => [true]]], 'longText', ['format' => 'plain'], [
        ['id' => 'f_switch000000', 'apiKey' => 'switch', 'type' => 'boolean', 'label' => 'Switch'],
        ['id' => 'f_summary00000', 'apiKey' => 'summary', 'type' => 'text', 'label' => 'Summary', 'condition' => ['field' => 'f_converted01a', 'values' => ['a']]],
    ]);

    expect($plan->to->condition?->field)->toBe('f_switch000000')
        ->and($plan->model->field('f_summary00000')?->condition)->toBeNull();
});

it('keeps how a field is generated while its new type can be, and what is generated from it', function (): void {
    $others = [
        ['id' => 'f_source000000', 'apiKey' => 'source', 'type' => 'text', 'label' => 'Source'],
        ['id' => 'f_summary00000', 'apiKey' => 'summary', 'type' => 'text', 'label' => 'Summary', 'generation' => ['fields' => ['f_converted01a'], 'instruction' => 'Sum it up']],
    ];
    $field = ['type' => 'text', 'generation' => ['fields' => ['f_source000000'], 'instruction' => 'Sum it up']];
    $longText = conversionPlan($field, 'longText', ['format' => 'plain'], $others);
    $slug = conversionPlan($field, 'slug', [], $others);

    expect($longText->to->generation?->fields)->toBe(['f_source000000'])
        ->and($longText->model->field('f_summary00000')?->generation?->fields)->toBe(['f_converted01a'])
        ->and($slug->to->generation)->toBeNull();
});
