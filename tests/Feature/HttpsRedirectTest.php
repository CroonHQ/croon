<?php

declare(strict_types=1);

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Paths;
use Croon\Tests\Support\TemporaryInstallation;

function installationRedirecting(bool $redirect): Paths
{
    $paths = TemporaryInstallation::create(installed: true);
    $file = new ConfigFile($paths->config());
    $config = $file->read();
    $file->write(new Config($config->installationId, $config->environment, $config->schemaEditing, $config->secret, $config->database, $config->updates, $redirect));

    return $paths;
}

it('sends plain HTTP to the same address over HTTPS, whatever the method', function (string $method, string $uri, string $target): void {
    $response = request($method, $uri, installationRedirecting(true)->root);

    expect($response->getStatusCode())->toBe(307)
        ->and($response->headers->get('Location'))->toBe($target);
})->with([
    ['GET', 'http://cms.example.com/admin/models?x=1&y=a%20b', 'https://cms.example.com/admin/models?x=1&y=a%20b'],
    ['POST', 'http://cms.example.com:8080/api/auth/login', 'https://cms.example.com/api/auth/login'],
]);

it('lets a site in the browser follow the redirect of the Content API, preflight included', function (): void {
    $paths = installationRedirecting(true);
    $response = request('GET', 'http://cms.example.com/api/content', $paths->root);

    expect(request('OPTIONS', 'http://cms.example.com/api/content', $paths->root)->getStatusCode())->toBe(204);

    expect($response->getStatusCode())->toBe(307)
        ->and($response->headers->get('Access-Control-Allow-Origin'))->toBe('*');
});

it('never redirects HTTPS, also when a proxy says it ended it, so it does not loop', function (string $uri, ?string $forwarded): void {
    $server = $forwarded === null ? [] : ['HTTP_X_FORWARDED_PROTO' => $forwarded];

    expect(request('GET', $uri, installationRedirecting(true)->root, $server)->getStatusCode())->toBe(200);
})->with([
    'HTTPS' => ['https://cms.example.com/api/health', null],
    'a proxy' => ['http://cms.example.com/api/health', 'https'],
]);

it('leaves plain HTTP alone unless config.php asks for it, and before Croon is installed', function (): void {
    expect(request('GET', 'http://cms.example.com/api/health', installationRedirecting(false)->root)->getStatusCode())->toBe(200)
        ->and(request('GET', 'http://cms.example.com/api/health')->getStatusCode())->toBe(200);
});
