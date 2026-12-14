<?php

declare(strict_types=1);

use Croon\Operations\Description;
use Croon\Operations\Shape;

it('writes an object as JSON Schema, requiring what is not optional', function (): void {
    $shape = Shape::object([
        'name' => Shape::string('Its name.', maxLength: 100),
        'id' => Shape::uuid('Its ID.')->optional(),
        'limit' => Shape::integer('How many.', minimum: 1, maximum: 100)->optional(),
        'kind' => Shape::enum('Its kind.', ['collection', 'singleton']),
        'tags' => Shape::list('Its tags.', Shape::string('A tag.'))->optional(),
        'titles' => Shape::map('A title per language.', Shape::string('The title.'))->optional(),
        'value' => Shape::any('Whatever the field takes.')->optional(),
    ]);

    expect(json_decode(json_encode($shape->toArray(), JSON_THROW_ON_ERROR), true))->toBe([
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string', 'description' => 'Its name.', 'maxLength' => 100],
            'id' => ['type' => 'string', 'format' => 'uuid', 'description' => 'Its ID.'],
            'limit' => ['type' => 'integer', 'description' => 'How many.', 'minimum' => 1, 'maximum' => 100],
            'kind' => ['type' => 'string', 'enum' => ['collection', 'singleton'], 'description' => 'Its kind.'],
            'tags' => ['type' => 'array', 'description' => 'Its tags.', 'items' => ['type' => 'string', 'description' => 'A tag.']],
            'titles' => ['type' => 'object', 'description' => 'A title per language.', 'additionalProperties' => ['type' => 'string', 'description' => 'The title.']],
            'value' => ['description' => 'Whatever the field takes.'],
        ],
        'required' => ['name', 'kind'],
    ])->and($shape->requiredProperties())->toBe(['name', 'kind']);
});

it('writes no properties as an empty object, not a list', function (): void {
    expect(json_encode(Shape::none()->toArray(), JSON_THROW_ON_ERROR))->toBe('{"type":"object","properties":{}}');
});

it('lets a value be null, among an enumeration too', function (): void {
    expect(Shape::uuid('A folder.')->nullable()->toArray()['type'])->toBe(['string', 'null'])
        ->and(Shape::enum('An order.', ['asc', 'desc'])->nullable()->toArray()['enum'])->toBe(['asc', 'desc', null])
        ->and(static fn(): Shape => Shape::any('Anything.')->nullable())->toThrow(LogicException::class);
});

it('takes only an object as the input of an operation', function (): void {
    expect(static fn(): Description => new Description('Does something.', Shape::string('Not an object.')))
        ->toThrow(LogicException::class);
});
