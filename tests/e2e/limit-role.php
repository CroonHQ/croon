<?php

declare(strict_types=1);

use Croon\Auth\ContentScope;
use Croon\Container;
use Croon\Paths;

/**
 * Limits a custom role of the end-to-end tests' installation to some
 * languages, as Croon Pro or an imported package would, since Community
 * only keeps or lifts such a limit:
 * `php limit-role.php <root> <role ID> <language code>...`.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $root, $id] = array_pad($argv, 3, '');
$roles = (new Container(new Paths($root)))->customRoles();
$role = $roles->find($id) ?? throw new RuntimeException(sprintf('Role "%s" does not exist.', $id));

$roles->update($role, $role->name, $role->description, $role->permissions, ContentScope::of($role->scope->models, array_slice($argv, 3)));
