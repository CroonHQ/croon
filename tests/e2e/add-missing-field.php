<?php

declare(strict_types=1);

use Croon\Container;
use Croon\Extension\LoadedPackage;
use Croon\Paths;
use Croon\Schema\Ids;
use Croon\Schema\Schema;
use Croon\Tests\Support\RatingPackage\RatingPackage;

/**
 * Adds a `rating` field of a package's type to a model of the end-to-end
 * tests' installation, as the package would while loaded: `php
 * add-missing-field.php <root> <model ID>`. The server loads no package,
 * so the panel then shows the field as one whose type is missing.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $root, $modelId] = array_pad($argv, 3, '');

$container = new Container(new Paths($root), packages: [new LoadedPackage('acme', new RatingPackage())]);
$field = $container->schemaReader()->field(['id' => Ids::field(), 'apiKey' => 'rating', 'type' => 'acme.rating', 'label' => 'Rating']);
$container->schemaEditor()->change(static function (Schema $schema) use ($modelId, $field): Schema {
    $model = $schema->model($modelId) ?? throw new RuntimeException("No model {$modelId}.");

    return $schema->withModel($model->withField($field));
});
