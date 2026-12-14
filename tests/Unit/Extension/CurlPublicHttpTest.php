<?php

declare(strict_types=1);

use Croon\Auth\Access;
use Croon\Auth\Actor;
use Croon\Auth\ContentScope;
use Croon\Auth\Permission;
use Croon\Extension\CurlPublicHttp;
use Croon\Extension\PublicHttp;
use Croon\Extension\PublicResponse;
use Croon\Operations\OperationContext;
use Croon\Tests\Support\FakeHostResolver;
use Croon\Users\User;
use Croon\Users\UserStatus;
use Croon\Webhooks\UrlGuard;

it('refuses, before connecting, a GET or POST that is not HTTPS or reaches a private network', function (): void {
    $resolver = new FakeHostResolver([
        'intranet.example.com' => ['10.0.0.7'],
        'metadata.example.com' => ['169.254.169.254'],
        'mixed.example.com' => ['93.184.215.14', '192.168.1.1'],
        'public.example.com' => ['93.184.215.14'],
    ]);
    $http = new CurlPublicHttp(new UrlGuard($resolver));

    foreach ([
        'http://public.example.com/oembed',
        'https://intranet.example.com/oembed',
        'https://metadata.example.com/latest',
        'https://mixed.example.com/oembed',
        'https://unknown.example.com/oembed',
        'https://127.0.0.1/oembed',
        'https://localhost/oembed',
        'https://user:secret@public.example.com/oembed',
        'ftp://public.example.com/file',
    ] as $url) {
        expect($http->get($url, 1000))->toEqual(PublicResponse::none(), $url)
            ->and($http->post($url, ['secret' => 'x'], 1000))->toEqual(PublicResponse::none(), $url);
    }

    // Only names in a well-formed HTTPS address were looked up, once for
    // each GET and POST; none was connected to.
    expect($resolver->lookups)->toBe(10);
});

it('refuses a JSON POST where a GET is refused, and headers that could add another', function (): void {
    $resolver = new FakeHostResolver([
        'intranet.example.com' => ['10.0.0.7'],
        'public.example.com' => ['93.184.215.14'],
    ]);
    $http = new CurlPublicHttp(new UrlGuard($resolver));

    foreach (['http://public.example.com/v1', 'https://intranet.example.com/v1', 'https://localhost/v1'] as $url) {
        expect($http->postJson($url, '{}', ['x-api-key' => 'secret'], 1000, 30))->toEqual(PublicResponse::none(), $url);
    }

    expect($http->postJson('https://public.example.com/v1', '{}', ['x-api-key' => "secret\r\nX-Other: 1"], 1000, 30))->toEqual(PublicResponse::none())
        ->and($http->postJson('https://public.example.com/v1', '{}', ['x-api-key' => "secret\0"], 1000, 30))->toEqual(PublicResponse::none())
        ->and($http->postJson('https://public.example.com/v1', '{}', ['x-api-key' => "sec\tret"], 1000, 30))->toEqual(PublicResponse::none())
        ->and($http->postJson('https://public.example.com/v1', '{}', ['bad header' => 'x'], 1000, 30))->toEqual(PublicResponse::none())
        // Refused before any lookup: only the private host was looked up.
        ->and($resolver->lookups)->toBe(2);
});

it('gives operations the outbound HTTP of their engine', function (): void {
    $http = new class implements PublicHttp {
        public function get(string $url, int $maxBytes): PublicResponse
        {
            return new PublicResponse(200, $url);
        }

        public function post(string $url, array $form, int $maxBytes): PublicResponse
        {
            return new PublicResponse(200, $url);
        }

        public function postJson(string $url, string $json, array $headers, int $maxBytes, int $timeoutSeconds): PublicResponse
        {
            return new PublicResponse(200, $url);
        }
    };
    $user = new User('u_editor', 'editor@example.com', 'Editor', 'editor', UserStatus::Active, null, '2026-11-29 00:00:00');
    $actor = Actor::user($user, new Access([Permission::ManageContent], ContentScope::of(null, null)));
    $now = new DateTimeImmutable('2026-11-29 10:00:00');

    expect((new OperationContext($actor, $now, $http))->http()->get('https://example.com/', 10)->body)->toBe('https://example.com/')
        ->and(fn() => (new OperationContext($actor, $now))->http())->toThrow(LogicException::class);
});
