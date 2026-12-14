<?php

declare(strict_types=1);

use Croon\Content\HiddenFields;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Model;
use Croon\Schema\SchemaReader;
use Croon\Tests\Support\BooleanConditions;

/**
 * A model where `details` shows while `open` is on, `more` while
 * `details` is on, `note` in a group shown while `open` is off, and
 * `caption` (translated) while the translated `visible` is on.
 */
function hiddenFieldsModel(): Model
{
    $on = static fn(string $field, bool $value = true): array => ['field' => $field, 'values' => [$value]];

    return (new SchemaReader(FieldTypes::core()))->model([
        'id' => 'm_post00000000',
        'apiKey' => 'post',
        'kind' => 'collection',
        'label' => 'Posts',
        'fields' => [
            ['id' => 'f_open00000000', 'apiKey' => 'open', 'type' => 'boolean', 'label' => 'Open'],
            ['id' => 'f_details00000', 'apiKey' => 'details', 'type' => 'boolean', 'label' => 'Details', 'condition' => $on('f_open00000000')],
            ['id' => 'f_more00000000', 'apiKey' => 'more', 'type' => 'text', 'label' => 'More', 'condition' => $on('f_details00000')],
            ['id' => 'f_note00000000', 'apiKey' => 'note', 'type' => 'text', 'label' => 'Note'],
            ['id' => 'f_visible00000', 'apiKey' => 'visible', 'type' => 'boolean', 'label' => 'Visible', 'localized' => true],
            ['id' => 'f_caption00000', 'apiKey' => 'caption', 'type' => 'text', 'label' => 'Caption', 'localized' => true, 'condition' => $on('f_visible00000')],
        ],
        'layout' => [
            'f_open00000000', 'f_details00000', 'f_more00000000', 'f_visible00000', 'f_caption00000',
            ['id' => 's_closed000000', 'kind' => 'group', 'label' => 'Closed', 'condition' => $on('f_open00000000', false), 'items' => ['f_note00000000']],
        ],
    ]);
}

it('hides nothing without an interpreter', function (): void {
    $hidden = new HiddenFields(null);

    expect($hidden->of(hiddenFieldsModel(), [], 'en'))->toBe([])
        ->and($hidden->canHide(hiddenFieldsModel()))->toBeFalse()
        ->and($hidden->mayHide(hiddenFieldsModel(), hiddenFieldsModel()->fields[1]))->toBeFalse();
});

it('hides fields by their own condition, their group, and their controller', function (): void {
    $hidden = new HiddenFields(new BooleanConditions());
    $model = hiddenFieldsModel();

    expect($hidden->of($model, [], null))->toBe(['f_details00000', 'f_more00000000', 'f_caption00000'])
        ->and($hidden->of($model, ['f_open00000000' => true], null))->toBe(['f_more00000000', 'f_caption00000', 'f_note00000000'])
        // `details` stays on but is hidden, so what it controls is hidden too.
        ->and($hidden->of($model, ['f_details00000' => true], null))->toBe(['f_details00000', 'f_more00000000', 'f_caption00000'])
        ->and($hidden->of($model, ['f_open00000000' => true, 'f_details00000' => true], null))->toBe(['f_caption00000', 'f_note00000000']);
});

it('works out translated fields in each language', function (): void {
    $hidden = new HiddenFields(new BooleanConditions());
    $values = ['f_open00000000' => true, 'f_details00000' => true, 'f_visible00000' => ['en' => true]];

    expect($hidden->of(hiddenFieldsModel(), $values, 'en'))->toBe(['f_note00000000'])
        ->and($hidden->of(hiddenFieldsModel(), $values, 'ca'))->toBe(['f_caption00000', 'f_note00000000']);
});

it('tells which fields values may hide', function (): void {
    $hidden = new HiddenFields(new BooleanConditions());
    $model = hiddenFieldsModel();

    expect(array_map(static fn($field): bool => $hidden->mayHide($model, $field), $model->fields))->toBe([false, true, true, false, true, true])
        ->and($hidden->canHide($model))->toBeTrue();
});

it('shows what a controller whose type is missing controls', function (): void {
    $model = (new SchemaReader(FieldTypes::core()))->model([
        'id' => 'm_post00000000',
        'apiKey' => 'post',
        'kind' => 'collection',
        'label' => 'Posts',
        'fields' => [
            ['id' => 'f_toggle000000', 'apiKey' => 'toggle', 'type' => 'acme.toggle', 'label' => 'Toggle', 'presentation' => ['editor' => 'toggle']],
            ['id' => 'f_more00000000', 'apiKey' => 'more', 'type' => 'text', 'label' => 'More', 'condition' => ['field' => 'f_toggle000000', 'values' => [true]]],
        ],
    ]);

    expect((new HiddenFields(new BooleanConditions(), BooleanConditions::fieldTypes()))->of($model, [], null))->toBe([])
        ->and((new HiddenFields(new BooleanConditions()))->of($model, [], null))->toBe(['f_more00000000']);
});
