<?php

declare(strict_types=1);

use Croon\Schema\Conversions\ConvertedField;
use Croon\Schema\Conversions\TranslationChange;
use Croon\Schema\Conversions\ValueOutcome;

it('keeps the chosen language when translation is turned off', function (): void {
    $off = TranslationChange::off('en', ['ca', 'en']);

    expect($off->reshape(['ca' => 'Hola', 'en' => 'Hello'], ['ca', 'en']))->toEqual(new ConvertedField('Hello', ValueOutcome::Changed, ['' => 'Hello']))
        ->and($off->reshape(['en' => 'Hello'], ['ca', 'en'])->outcome)->toBe(ValueOutcome::Kept)
        ->and($off->reshape(['ca' => 'Hola'], ['ca', 'en']))->toEqual(new ConvertedField(null, ValueOutcome::Cleared, []))
        ->and($off->reshape(null, ['ca', 'en'])->outcome)->toBeNull();
});

it('moves the shared value into the chosen languages when translation is turned on', function (): void {
    expect(TranslationChange::on(['ca'], ['ca', 'en'])->reshape(3, ['ca', 'en'])->stored)->toBe(['ca' => 3])
        ->and(TranslationChange::on(['ca', 'en'], ['ca', 'en'])->reshape('x', ['ca', 'en'])->values)->toBe(['ca' => 'x', 'en' => 'x'])
        ->and(TranslationChange::on(['ca'], ['ca', 'en'])->reshape('x', ['ca', 'en'])->outcome)->toBe(ValueOutcome::Kept);
});

it('keeps values already in their new shape, so a batch that runs again changes nothing', function (): void {
    $off = TranslationChange::off('en', ['ca', 'en']);
    $on = TranslationChange::on(['ca', 'en'], ['ca', 'en']);

    expect($off->reshape('Hello', ['ca', 'en']))->toEqual(new ConvertedField('Hello', ValueOutcome::Kept, ['' => 'Hello']))
        // Lists and objects that are not keyed by language are single values.
        ->and($off->reshape(['red', 'blue'], ['ca', 'en'])->stored)->toBe(['red', 'blue'])
        ->and($off->reshape(['latitude' => 41.39, 'longitude' => 2.17], ['ca', 'en'])->stored)->toBe(['latitude' => 41.39, 'longitude' => 2.17])
        ->and($on->reshape(['ca' => 'x'], ['ca', 'en']))->toEqual(new ConvertedField(['ca' => 'x'], ValueOutcome::Kept, ['ca' => 'x']))
        ->and($on->reshape($on->reshape('x', ['ca', 'en'])->stored, ['ca', 'en'])->stored)->toBe(['ca' => 'x', 'en' => 'x'])
        ->and($off->reshape($off->reshape(['ca' => 'Hola', 'en' => 'Hi'], ['ca', 'en'])->stored, ['ca', 'en'])->stored)->toBe('Hi');
});

it('reads values that still hold a removed language as translated', function (): void {
    $off = TranslationChange::off('ca', ['ca', 'en']);

    expect($off->reshape(['ca' => 'x', 'fr' => 'y'], ['ca', 'en']))->toEqual(new ConvertedField('x', ValueOutcome::Changed, ['' => 'x']))
        ->and($off->reshape(['fr' => 'y', 'pt-BR' => 'z'], ['ca', 'en']))->toEqual(new ConvertedField(null, ValueOutcome::Cleared, []))
        ->and(TranslationChange::on(['ca'], ['ca', 'en'])->reshape(['fr' => 'y'], ['ca', 'en'])->stored)->toBe(['fr' => 'y']);
});

it('keeps objects that are not keyed by language as single values', function (): void {
    $off = TranslationChange::off('ca', ['ca', 'en']);
    $location = ['latitude' => 41.39, 'longitude' => 2.17];

    expect($off->reshape($location, ['ca', 'en']))->toEqual(new ConvertedField($location, ValueOutcome::Kept, ['' => $location]))
        ->and(TranslationChange::on(['ca'], ['ca', 'en'])->reshape($location, ['ca', 'en'])->stored)->toBe(['ca' => $location])
        ->and($off->reshape(['name' => 'x', 'id' => 3], ['ca', 'en'])->stored)->toBe(['name' => 'x', 'id' => 3])
        // A shared JSON object keyed only by language codes reads as translated: a known ambiguity.
        ->and($off->reshape(['id' => 1, 'it' => 2], ['ca', 'en'])->outcome)->toBe(ValueOutcome::Cleared);
});

it('keeps the languages of each record', function (): void {
    $off = TranslationChange::off('ca', ['ca', 'en']);

    expect(TranslationChange::on(['ca', 'en'], ['ca', 'en'])->reshape('x', ['en'])->stored)->toBe(['en' => 'x'])
        // Not written in the primary language: the value goes to the record's first one.
        ->and(TranslationChange::on(['ca'], ['ca', 'en'])->reshape('x', ['en'])->stored)->toBe(['en' => 'x'])
        ->and($off->reshape(['ca' => 'x', 'en' => 'y'], ['ca', 'en'])->stored)->toBe('x')
        // Not written in the chosen language: the value ends empty.
        ->and($off->reshape(['en' => 'y'], ['en']))->toEqual(new ConvertedField(null, ValueOutcome::Cleared, []));
});
