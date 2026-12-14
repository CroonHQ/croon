<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Paths;
use Croon\Users\Role;

/**
 * Adds an active person to the end-to-end tests' installation without an
 * invitation: `php create-person.php <root> <name> <email> <password> <role>`,
 * where the role is a built-in one or the ID of a custom role.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $root, $name, $email, $password, $role] = array_pad($argv, 6, '');

(new Container(new Paths($root)))->users()->create($name, $email, $password, Role::tryFrom($role)->value ?? $role);
