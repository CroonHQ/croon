<?php

declare(strict_types=1);

use Croon\Paths;
use Croon\Tests\Support\FakePro;

/**
 * Installs a Pro package for the end-to-end tests, never shipped:
 * `php install-pro.php <root>` installs one signed with a key made for the
 * run, which brings an extension that loads and one it left out
 * (`test-release.php <root> --forget` makes config.php forget the key).
 * The extension that loads, `acme`, adds the rating field type and panel
 * code that offers it in the type picker.
 */
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$paths = new Paths($argv[1] ?? '');
$panel = $paths->root . '/extensions/acme/panel';

if (! is_dir($panel)) {
    mkdir($panel, recursive: true);
}

file_put_contents($panel . '/main.js', <<<'JS'
    export function register(registries) {
      registries.fieldVariants.add({ name: 'acmeRating', family: 'number', type: 'acme.rating', settings: {}, icon: () => null, messages: 'acme.rating' })
      registries.translations.add('en', { acme: { rating: { label: 'Stars', hint: 'A rating from one to five stars' } } })
    }

    JS);

$acme = 'new class implements \Croon\Extension\Extension { public function register(\Croon\Extension\Registry $registry): void { (new \Croon\Tests\Support\RatingPackage\RatingPackage())->register($registry); $registry->addPanelModule(\'extensions/acme/panel/main.js\'); } }';
FakePro::install($paths, register: '', extensions: "[\\Croon\\Extension\\InstalledExtension::loaded('acme', '1.0.0', {$acme}), \\Croon\\Extension\\InstalledExtension::refused('old', '0.1.0', 'contract_mismatch')]");
