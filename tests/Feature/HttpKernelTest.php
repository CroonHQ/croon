<?php

declare(strict_types=1);

use Croon\Application;

it('reports health and version', function (): void {
    $response = request('GET', '/api/health');

    expect($response->getStatusCode())->toBe(200)
        ->and(body($response))->toBe(['status' => 'ok', 'version' => Application::VERSION, 'maintenance' => false]);
});

it('answers HEAD requests without a body', function (): void {
    $response = request('HEAD', '/api/health');

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe('');
});

it('sends the security headers with every response, failures included', function (string $method, string $uri): void {
    $response = request($method, $uri);

    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Referrer-Policy'))->toBe('strict-origin-when-cross-origin')
        ->and($response->headers->has('Strict-Transport-Security'))->toBeFalse();
})->with([
    ['GET', '/api/health'],
    ['GET', '/nope'],
    ['POST', '/api/health'],
]);

it('answers unknown routes with a problem response', function (): void {
    $response = request('GET', '/nope');

    expect($response->getStatusCode())->toBe(404)
        ->and($response->headers->get('Content-Type'))->toBe('application/problem+json')
        ->and(body($response))->toMatchArray(['status' => 404, 'title' => 'Not Found']);
});

it('rejects disallowed methods and lists the allowed ones', function (): void {
    $response = request('POST', '/api/health');

    expect($response->getStatusCode())->toBe(405)
        ->and($response->headers->get('Allow'))->toBe('GET, HEAD');
});

it('answers a malformed Host header with a bad request', function (): void {
    $response = request('GET', '/api/health', server: ['HTTP_HOST' => 'bad host<']);

    expect($response->getStatusCode())->toBe(400)
        ->and($response->headers->get('Content-Type'))->toBe('application/problem+json');
});
