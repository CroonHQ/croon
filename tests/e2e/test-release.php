<?php

declare(strict_types=1);

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Config\UpdateConfig;
use Croon\Paths;
use Croon\Tests\Support\FakeRelease;

/**
 * Prepares a release for the end-to-end tests, never shipped:
 * `php test-release.php <root> <folder> <feed-url> <version>` writes a small
 * release signed with a key made for the run into `<folder>`, with its
 * manifest and `stable.json`, and makes the installation at `<root>` read
 * that feed and trust that key; `php test-release.php <root> --forget` puts
 * config.php back as the installer wrote it.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

[, $root, $folder, $feed, $version] = array_pad($argv, 5, '');
$file = new ConfigFile((new Paths($root))->config());
$config = $file->read();
$updates = new UpdateConfig();

if ($folder !== '--forget') {
    $release = FakeRelease::build($folder, $version, [
        'index.php' => "<?php // Croon {$version}\n",
        'src/Application.php' => "<?php // Croon {$version}\n",
        'media/.htaccess' => "# Croon {$version}'s media rules\n",
    ]);
    file_put_contents($folder . '/stable.json', $release->feed());
    file_put_contents($folder . '/croon-' . $version . '.json', $release->envelope);
    $updates = new UpdateConfig($feed, [base64_encode($release->publicKey)]);
}

$file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, $updates));
