<?php

declare(strict_types=1);

use Croon\Schema\Condition;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Schema;
use Croon\Schema\SchemaReader;
use Croon\Tests\Support\BooleanConditions;
use Croon\Validation\ValidationFailed;

/**
 * A post model: `external` (boolean), `url` shown while it is on, and
 * `summary`, with `$fields` and `$extra` replacing them.
 *
 * @param  array<string, array<string, mixed>>  $fields  by API name, merged into the defaults
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function conditionsModelData(array $fields = [], array $extra = []): array
{
    $defaults = [
        'external' => ['id' => 'f_external0000', 'apiKey' => 'external', 'type' => 'boolean', 'label' => 'External'],
        'url' => ['id' => 'f_url000000000', 'apiKey' => 'url', 'type' => 'url', 'label' => 'URL', 'condition' => ['field' => 'f_external0000', 'values' => [true]]],
        'summary' => ['id' => 'f_summary00000', 'apiKey' => 'summary', 'type' => 'text', 'label' => 'Summary'],
    ];

    foreach ($fields as $apiKey => $field) {
        $defaults[$apiKey] = array_replace($defaults[$apiKey] ?? [], $field);
    }

    return ['id' => 'm_post00000000', 'apiKey' => 'post', 'kind' => 'collection', 'label' => 'Posts', 'fields' => array_values($defaults)] + $extra;
}

/**
 * @param  array<string, mixed>  $data
 * @return array<string, string>
 */
function conditionsReadErrors(array $data): array
{
    try {
        (new SchemaReader(FieldTypes::core()))->model($data);
    } catch (ValidationFailed $exception) {
        return $exception->errors;
    }

    return [];
}

/**
 * The problems of the conditions of a model, as `key` => code by the
 * target's path.
 *
 * @param  array<string, mixed>  $data
 * @return array<string, string>
 */
function conditionsProblems(array $data, ?FieldTypes $types = null): array
{
    $types ??= FieldTypes::core();
    $schema = (new Schema())->withModel((new SchemaReader($types))->model($data));
    $found = [];

    foreach ($schema->conditionProblems($types) as ['path' => $path, 'key' => $key, 'code' => $code]) {
        $found["{$path}.{$key}"] = $code;
    }

    return $found;
}

it('reads and writes the condition of a field after its presentation, only when set', function (): void {
    $model = (new SchemaReader(FieldTypes::core()))->model(conditionsModelData());
    $url = $model->field('f_url000000000');

    expect($url?->condition)->toEqual(new Condition('f_external0000', [true]))
        ->and(array_keys($url?->toArray() ?? []))->toBe(['id', 'apiKey', 'type', 'label', 'required', 'localized', 'default', 'settings', 'validations', 'presentation', 'condition'])
        ->and($model->field('f_summary00000')?->toArray())->not->toHaveKey('condition')
        ->and((new SchemaReader(FieldTypes::core()))->model($model->toArray()))->toEqual($model)
        ->and((new SchemaReader(FieldTypes::core()))->field(['id' => 'f_url000000000', 'apiKey' => 'url', 'type' => 'url', 'label' => 'URL', 'condition' => null])->condition)->toBeNull();
});

it('refuses conditions of the wrong shape', function (mixed $condition, array $errors): void {
    expect(conditionsReadErrors(conditionsModelData(['url' => ['condition' => $condition]])))->toBe($errors);
})->with([
    'not an object' => [['f_external0000'], ['fields.1.condition' => 'invalid']],
    'without values' => [['field' => 'f_external0000'], ['fields.1.condition' => 'invalid']],
    'a field that is no ID' => [['field' => 'external', 'values' => [true]], ['fields.1.condition.field' => 'invalid']],
    'no values' => [['field' => 'f_external0000', 'values' => []], ['fields.1.condition.values' => 'invalid']],
    'repeated values' => [['field' => 'f_external0000', 'values' => ['a', 'a']], ['fields.1.condition.values' => 'invalid']],
    'a number' => [['field' => 'f_external0000', 'values' => [1]], ['fields.1.condition.values' => 'invalid']],
    'an unknown key' => [['field' => 'f_external0000', 'values' => [true], 'match' => 'all'], ['fields.1.condition.match' => 'unknown']],
]);

it('reads the condition of a group, after collapsed and before its items, never of a tab', function (): void {
    $group = ['id' => 's_link00000000', 'kind' => 'group', 'label' => 'Link', 'condition' => ['field' => 'f_external0000', 'values' => [true]], 'items' => ['f_summary00000']];
    $model = (new SchemaReader(FieldTypes::core()))->model(conditionsModelData(extra: ['layout' => ['f_external0000', 'f_url000000000', $group]]));
    $tab = ['id' => 's_main00000000', 'kind' => 'tab', 'label' => 'Main', 'condition' => ['field' => 'f_external0000', 'values' => [true]], 'items' => ['f_external0000', 'f_url000000000', 'f_summary00000']];

    expect(array_keys($model->layout->groups()['layout.2']->toArray()))->toBe(['id', 'kind', 'label', 'collapsed', 'condition', 'items'])
        ->and($model->layout->groupOf('f_summary00000')?->condition)->toEqual(new Condition('f_external0000', [true]))
        ->and(conditionsReadErrors(conditionsModelData(extra: ['layout' => [$tab]])))->toBe(['layout.0.condition' => 'unknown'])
        ->and(conditionsReadErrors(conditionsModelData(extra: ['layout' => ['f_external0000', 'f_url000000000', ['condition' => ['field' => 'f_external0000']] + $group]])))->toBe(['layout.2.condition' => 'invalid']);
});

it('refuses a condition on itself, on a missing field, or on a field of its own group', function (): void {
    $group = ['id' => 's_link00000000', 'kind' => 'group', 'label' => 'Link', 'condition' => ['field' => 'f_summary00000', 'values' => [true]], 'items' => ['f_summary00000']];

    expect(conditionsProblems(conditionsModelData(['url' => ['condition' => ['field' => 'f_url000000000', 'values' => [true]]]])))->toBe(['fields.1.condition.field' => 'invalid_reference'])
        ->and(conditionsProblems(conditionsModelData(['url' => ['condition' => ['field' => 'f_gone00000000', 'values' => [true]]]])))->toBe(['fields.1.condition.field' => 'invalid_reference'])
        ->and(conditionsProblems(conditionsModelData(extra: ['layout' => ['f_external0000', 'f_url000000000', $group]])))->toBe(['layout.2.condition.field' => 'invalid_reference']);
});

it('refuses controllers that lead back to what they control', function (): void {
    $loop = conditionsModelData(['external' => ['condition' => ['field' => 'f_url000000000', 'values' => ['x']]]]);
    $group = ['id' => 's_link00000000', 'kind' => 'group', 'label' => 'Link', 'condition' => ['field' => 'f_url000000000', 'values' => [true]], 'items' => ['f_external0000']];

    expect(conditionsProblems($loop))->toBe(['fields.0.condition.field' => 'cycle', 'fields.1.condition.field' => 'cycle'])
        ->and(conditionsProblems(conditionsModelData(extra: ['layout' => [$group, 'f_url000000000', 'f_summary00000']])))->toBe(['fields.1.condition.field' => 'cycle', 'layout.0.condition.field' => 'cycle']);
});

it('asks the interpreter, with its errors under the condition', function (): void {
    $data = conditionsModelData([
        'url' => ['condition' => ['field' => 'f_external0000', 'values' => [true, 'yes']]],
        'summary' => ['condition' => ['field' => 'f_url000000000', 'values' => ['x']]],
    ]);
    $translated = conditionsModelData(['external' => ['localized' => true]]);

    expect(conditionsProblems($data))->toBe([])
        ->and(conditionsProblems($data, BooleanConditions::fieldTypes()))->toBe(['fields.1.condition.values.1' => 'not_allowed', 'fields.2.condition.field' => 'unsupported'])
        ->and(conditionsProblems($translated, BooleanConditions::fieldTypes()))->toBe(['fields.1.condition' => 'not_localized']);
});

it('does not ask the interpreter about a field whose type is missing', function (): void {
    $data = conditionsModelData(['external' => ['type' => 'acme.toggle', 'presentation' => ['editor' => 'toggle']]]);

    expect(conditionsProblems($data, BooleanConditions::fieldTypes()))->toBe([]);
});

it('removes the conditions naming a field when it is removed', function (): void {
    $group = ['id' => 's_link00000000', 'kind' => 'group', 'label' => 'Link', 'condition' => ['field' => 'f_external0000', 'values' => [true]], 'items' => ['f_summary00000']];
    $model = (new SchemaReader(FieldTypes::core()))->model(conditionsModelData(extra: ['layout' => ['f_external0000', 'f_url000000000', $group]]));
    $without = $model->withoutField('f_external0000', FieldTypes::core());

    expect($without->field('f_url000000000')?->condition)->toBeNull()
        ->and($without->layout->groupOf('f_summary00000')?->condition)->toBeNull()
        ->and($without->hasConditions())->toBeFalse()
        ->and($model->hasConditions())->toBeTrue()
        ->and($model->withoutField('f_summary00000', FieldTypes::core())->field('f_url000000000')?->condition)->not->toBeNull();
});

it('keeps conditions as plain values', function (): void {
    expect(Condition::read(['field' => 'f_external0000', 'values' => ['a', false]])->toArray())->toBe(['field' => 'f_external0000', 'values' => ['a', false]])
        ->and(fn(): Condition => Condition::read('x', 'layout.0.condition'))->toThrow(ValidationFailed::class);
});
