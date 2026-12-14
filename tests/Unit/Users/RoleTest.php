<?php

declare(strict_types=1);

use Croon\Auth\Permission;
use Croon\Users\Role;

it('gives admins every permission', function (): void {
    expect(Role::Admin->permissions())->toBe(Permission::cases());
});

it('keeps people and project settings with admins', function (Role $role): void {
    expect($role->access()->permits(Permission::ManageUsers))->toBeFalse()
        ->and($role->access()->permits(Permission::ManageProject))->toBeFalse();
})->with([Role::Developer, Role::Editor]);

it('knows which roles another role may hand out', function (Role $role, Role $other, bool $includes): void {
    expect($role->access()->includes($other->access()))->toBe($includes);
})->with([
    [Role::Admin, Role::Developer, true],
    [Role::Admin, Role::Editor, true],
    [Role::Developer, Role::Developer, true],
    [Role::Developer, Role::Admin, false],
    [Role::Developer, Role::Editor, true],
    [Role::Editor, Role::Developer, false],
]);
