<?php

declare(strict_types=1);

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\UpdateConfig;
use Croon\Paths;

/**
 * Points the end-to-end tests' installation at a license service, never
 * shipped: `php license-service.php <root> <url>` sets `updates.licenses`
 * in config.php. The rest of config.php stays as it is.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $root, $url] = array_pad($argv, 3, '');
$file = new ConfigFile((new Paths($root))->config());
$config = $file->read();
$updates = $config->updates;

$file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, new UpdateConfig($updates->feed, $updates->keys, $url)));
