<?php

declare(strict_types=1);

use Croon\Extension\Extension;
use Croon\Extension\Registry;
use Croon\Tests\Support\TemporaryInstallation;

it('sends the root URL to the installer, then to the panel', function (bool $installed, string $target): void {
    $paths = TemporaryInstallation::create($installed);

    expect(request('GET', '/', $paths->root)->headers->get('Location'))->toBe($target);
})->with([
    'before installing' => [false, '/install/'],
    'after installing' => [true, '/admin/'],
]);

it('serves the panel only once installed', function (): void {
    expect(request('GET', '/admin', TemporaryInstallation::create()->root)->headers->get('Location'))
        ->toBe('/install/');
});

it('serves the installer only before installing', function (): void {
    expect(request('GET', '/install', TemporaryInstallation::create(installed: true)->root)->headers->get('Location'))
        ->toBe('/admin/');
});

it('serves an app shell with base URLs for every URL under its prefix', function (string $uri, bool $installed): void {
    $response = request('GET', $uri, TemporaryInstallation::create($installed)->root);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())
        ->toContain('<base href="/assets/panel/">')
        ->toContain('<meta name="croon-base" content="">')
        ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
        ->and($response->headers->get('Content-Security-Policy'))
        ->toContain("default-src 'self'")
        ->toContain("script-src 'self';")
        ->toContain("frame-ancestors 'none'");
})->with([
    ['/admin', true],
    ['/admin/', true],
    ['/admin/models/news', true],
    ['/install', false],
    ['/install/', false],
]);

it('points base URLs at the install subfolder', function (): void {
    $paths = TemporaryInstallation::create(installed: true);

    $response = request('GET', '/cms/admin', $paths->root, [
        'SCRIPT_NAME' => '/cms/index.php',
        'SCRIPT_FILENAME' => $paths->root . '/index.php',
    ]);

    expect($response->getContent())
        ->toContain('<base href="/cms/assets/panel/">')
        ->toContain('<meta name="croon-base" content="/cms">');
});

it('refuses a shell without a plain head tag', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    file_put_contents($paths->panel('index.html'), '<html><head lang="en"></head></html>');

    expect(request('GET', '/admin', $paths->root)->getStatusCode())->toBe(503);
});

it('explains when the panel has not been built', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    unlink($paths->panel('index.html'));

    $response = request('GET', '/admin', $paths->root);

    expect($response->getStatusCode())->toBe(503)
        ->and(body($response))->toMatchArray(['detail' => 'The Croon interface has not been built.']);
});

it('lists the panel code of the packages loaded, in the panel only', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    mkdir($paths->root . '/pro/panel', recursive: true);
    file_put_contents($paths->root . '/pro/panel/main.js', 'export function register() {}');
    testPackages([new readonly class implements Extension {
        public function register(Registry $registry): void
        {
            $registry->addPanelModule('pro/panel/main.js');
            $registry->addPanelModule('extensions/acme/panel/main.js');
        }
    }]);

    $panel = request('GET', '/cms/admin', $paths->root, ['SCRIPT_NAME' => '/cms/index.php', 'SCRIPT_FILENAME' => $paths->root . '/index.php']);

    $installer = request('GET', '/install', TemporaryInstallation::create()->root);
    testPackages([]);

    expect($panel->getContent())->toContain('<meta name="croon-modules" content="/cms/pro/panel/main.js?v=' . hash('xxh3', 'export function register() {}') . ' /cms/extensions/acme/panel/main.js">')
        ->and($installer->getContent())->not->toContain('croon-modules')
        ->and(request('GET', '/admin', $paths->root)->getContent())->not->toContain('croon-modules');
});
