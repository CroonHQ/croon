<?php

declare(strict_types=1);

use Croon\Users\Role;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;

it('reads typed values', function (): void {
    $input = new Input(['name' => '  Agent ', 'readOnly' => true, 'limit' => 20, 'role' => 'editor']);

    expect($input->text('name'))->toBe('Agent')
        ->and($input->bool('readOnly'))->toBeTrue()
        ->and($input->int('limit', default: 50, min: 1, max: 100))->toBe(20)
        ->and($input->enum('role', Role::class))->toBe(Role::Editor)
        ->and($input->uuid('id', required: false))->toBeNull();

    $input->validate();
});

it('collects every problem before failing', function (): void {
    $input = new Input(['name' => str_repeat('a', 6), 'readOnly' => 'yes', 'limit' => 500, 'id' => 'nope']);
    $input->text('name', maxLength: 5);
    $input->bool('readOnly');
    $input->int('limit', default: 50, min: 1, max: 100);
    $input->enum('role', Role::class);
    $input->uuid('id');

    try {
        $input->validate();
        $errors = [];
    } catch (ValidationFailed $exception) {
        $errors = $exception->errors;
    }

    expect($errors)->toBe([
        'name' => 'too_long',
        'readOnly' => 'invalid',
        'limit' => 'invalid',
        'role' => 'required',
        'id' => 'invalid',
    ]);
});
