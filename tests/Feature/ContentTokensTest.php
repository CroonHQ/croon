<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;

it('lists content tokens without their secrets', function (): void {
    $content = ContentFixture::create();
    $secret = $content->contentToken(preview: true);

    $list = operation($content->paths, $content->session, 'contentTokens.list');

    expect(json($list, 'tokens.0'))->toMatchArray(['name' => 'Site', 'preview' => true])
        ->and($list->getContent())->not->toContain($secret);
});

it('revokes content tokens at once', function (): void {
    $content = ContentFixture::create();
    $secret = $content->contentToken();
    $id = json(operation($content->paths, $content->session, 'contentTokens.list'), 'tokens.0.id');

    expect(operation($content->paths, $content->session, 'contentTokens.revoke', ['id' => $id])->getStatusCode())->toBe(200)
        ->and($content->get('/api/content/news', $secret)->getStatusCode())->toBe(401)
        ->and(operation($content->paths, $content->session, 'contentTokens.revoke', ['id' => $id])->getStatusCode())->toBe(404);
});

it('validates content token input and keeps tokens from creating them', function (): void {
    $content = ContentFixture::create();
    $agent = json(operation($content->paths, $content->session, 'tokens.create', ['name' => 'Agent', 'role' => 'admin']), 'secret');

    expect(json(operation($content->paths, $content->session, 'contentTokens.create', ['name' => ' ', 'preview' => 'yes']), 'errors'))
        ->toBe(['name' => 'required', 'preview' => 'invalid'])
        ->and(json(operation($content->paths, is_string($agent) ? $agent : '', 'contentTokens.create', ['name' => 'Site']), 'reason'))
        ->toBe('users_only');
});

it('never accepts content tokens on the admin API', function (): void {
    $content = ContentFixture::create();

    expect(operation($content->paths, $content->contentToken(preview: true), 'me.get')->getStatusCode())->toBe(401);
});
