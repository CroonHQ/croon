<?php

declare(strict_types=1);

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\UpdateConfig;
use Croon\Paths;
use Croon\Tests\Support\FakeProRelease;

/**
 * Prepares a Croon Pro release for the end-to-end tests, never shipped:
 * `php pro-release.php <root> <folder> <version> <license-service-url> [<contract>]`
 * writes a small Pro release and its signed manifest
 * (`croon-pro-<version>.json`) into `<folder>`, where the development
 * license service offers it, signed with a key made for the run, and makes
 * the installation at `<root>` trust that key and ask that service. It is
 * made for this Croon's contract unless `<contract>` names another.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $root, $folder, $version, $service, $contract] = array_pad($argv, 6, '');
$secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
$release = FakeProRelease::build($folder, $version, $secretKey, contract: $contract === '' ? null : (int) $contract);
file_put_contents($folder . '/croon-pro-' . $version . '.json', $release->envelope);

$file = new ConfigFile((new Paths($root))->config());
$config = $file->read();
$keys = [...$config->updates->keys, base64_encode(sodium_crypto_sign_publickey_from_secretkey($secretKey))];
$file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, new UpdateConfig($config->updates->feed, $keys, $service)));
