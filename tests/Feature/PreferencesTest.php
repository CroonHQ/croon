<?php

declare(strict_types=1);

use Croon\Tests\Support\ContentFixture;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

it('gives people the default preferences until they choose', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Editor);

    expect(body(operation($paths, signIn($paths), 'account.preferences.get')))->toBe(['preferences' => [
        'theme' => 'system',
        'language' => null,
        'dateFormat' => 'system',
        'clock24' => null,
        'timeZone' => null,
        'listColumns' => [],
    ]]);
});

it('changes only the preferences sent, and keeps them for the person', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Editor);
    createUser($paths, Role::Editor, 'grace@example.com');
    $session = signIn($paths);

    operation($paths, $session, 'account.preferences.update', ['theme' => 'dark', 'timeZone' => 'Europe/Madrid', 'clock24' => true]);
    $updated = operation($paths, $session, 'account.preferences.update', ['dateFormat' => 'dmy', 'clock24' => null]);

    expect($updated->getStatusCode())->toBe(200)
        ->and(json($updated, 'preferences'))->toMatchArray(['theme' => 'dark', 'dateFormat' => 'dmy', 'clock24' => null, 'timeZone' => 'Europe/Madrid'])
        ->and(json(operation($paths, signIn($paths), 'account.preferences.get'), 'preferences.theme'))->toBe('dark')
        ->and(json(operation($paths, signIn($paths, 'grace@example.com'), 'account.preferences.get'), 'preferences.theme'))->toBe('system');
});

it('offers the panel languages, and follows the browser again with null', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Editor);
    $session = signIn($paths);

    expect(json(operation($paths, $session, 'account.preferences.update', ['language' => 'ca']), 'preferences.language'))->toBe('ca')
        ->and(json(operation($paths, $session, 'account.preferences.update', ['theme' => 'dark']), 'preferences.language'))->toBe('ca')
        ->and(json(operation($paths, $session, 'account.preferences.update', ['language' => 'es']), 'preferences.language'))->toBe('es')
        ->and(json(operation($paths, $session, 'account.preferences.update', ['language' => 'pt']), 'preferences.language'))->toBe('pt')
        ->and(json(operation($paths, $session, 'account.preferences.update', ['language' => null]), 'preferences.language'))->toBeNull();
});

it('validates every preference', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Editor);

    $response = operation($paths, signIn($paths), 'account.preferences.update', [
        'theme' => 'sepia',
        'language' => 'tlh',
        'dateFormat' => 'd.m.y',
        'clock24' => 'yes',
        'timeZone' => 'Mars/Olympus_Mons',
        'fontSize' => 'large',
        'listColumns' => ['m_aaaaaaaaaaaa' => ['fields' => ['f_bbbbbbbbbbbb', 'f_bbbbbbbbbbbb', 3], 'status' => 'no', 'width' => 2], 'news' => []],
    ]);

    expect($response->getStatusCode())->toBe(422)
        ->and(json($response, 'errors'))->toBe([
            'fontSize' => 'unknown',
            'theme' => 'invalid',
            'dateFormat' => 'invalid',
            'language' => 'invalid',
            'clock24' => 'invalid',
            'timeZone' => 'invalid',
            'listColumns.m_aaaaaaaaaaaa.width' => 'unknown',
            'listColumns.m_aaaaaaaaaaaa.fields.1' => 'duplicate',
            'listColumns.m_aaaaaaaaaaaa.fields.2' => 'invalid',
            'listColumns.m_aaaaaaaaaaaa.status' => 'invalid',
            'listColumns.news' => 'invalid',
        ]);
});

it('keeps personal list columns for models and fields that exist, and resets them', function (): void {
    $fixture = ContentFixture::create();
    $columns = ['fields' => [$fixture->fields['price'], $fixture->fields['body'], 'f_gonegonegone', $fixture->fields['featured']], 'status' => false];
    $updated = operation($fixture->paths, $fixture->session, 'account.preferences.update', ['listColumns' => [
        $fixture->newsModel => $columns,
        'm_gonegonegone' => ['fields' => []],
    ]]);

    // Long text cannot be a column; unknown models and fields are dropped.
    expect(json($updated, 'preferences.listColumns'))->toBe([$fixture->newsModel => [
        'fields' => [$fixture->fields['price'], $fixture->fields['featured']],
        'languages' => true,
        'status' => false,
        'updated' => true,
    ]]);

    operation($fixture->paths, $fixture->session, 'fields.delete', ['modelId' => $fixture->newsModel, 'id' => $fixture->fields['price']]);

    expect(json(operation($fixture->paths, $fixture->session, 'account.preferences.get'), "preferences.listColumns.{$fixture->newsModel}.fields"))
        ->toBe([$fixture->fields['featured']]);

    $reset = operation($fixture->paths, $fixture->session, 'account.preferences.update', ['listColumns' => [$fixture->newsModel => null]]);

    expect(json($reset, 'preferences.listColumns'))->toBe([])
        ->and((string) $reset->getContent())->toContain('"listColumns":{}');
});

it('accepts the time zones browsers know, legacy names included', function (string $zone, int $status): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Editor);

    expect(operation($paths, signIn($paths), 'account.preferences.update', ['timeZone' => $zone])->getStatusCode())->toBe($status);
})->with([
    'canonical' => ['Asia/Kolkata', 200],
    'legacy' => ['Asia/Calcutta', 200],
    'UTC' => ['UTC', 200],
    'placeholder' => ['Factory', 422],
]);

it('keeps preference changes out of the operation log', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $session = signIn($paths);
    operation($paths, $session, 'account.preferences.update', ['theme' => 'dark']);
    operation($paths, $session, 'account.preferences.update', ['theme' => 'sepia']);

    expect(array_column((array) json(operation($paths, $session, 'operations.list'), 'entries'), 'operation'))
        ->not->toContain('account.preferences.update');
});

it('refuses preferences to API tokens', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    createUser($paths, Role::Admin);
    $secret = json(operation($paths, signIn($paths), 'tokens.create', ['name' => 'Agent', 'role' => 'editor', 'readOnly' => false]), 'secret');
    $token = is_string($secret) ? $secret : '';

    expect(operation($paths, $token, 'account.preferences.get')->getStatusCode())->toBe(403)
        ->and(json(operation($paths, $token, 'account.preferences.update', ['theme' => 'dark']), 'reason'))->toBe('users_only');
});
