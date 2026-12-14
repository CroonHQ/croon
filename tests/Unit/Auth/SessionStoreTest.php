<?php

declare(strict_types=1);

use Croon\Auth\SessionStore;
use Croon\Container;
use Croon\Tests\Support\FrozenClock;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Users\Role;

it('expires sessions after two weeks without use', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $user = createUser($paths, Role::Admin);
    $clock = new FrozenClock();
    $sessions = (new Container($paths, $clock))->sessions();
    $secret = $sessions->start($user);

    $clock->advance('P13D');
    expect($sessions->resolve($secret)?->id)->toBe($user->id);

    $clock->advance('P13D');
    expect($sessions->resolve($secret)?->id)->toBe($user->id);

    $clock->advance(SessionStore::IDLE_LIFETIME);
    expect($sessions->resolve($secret))->toBeNull();
});

it('does not resolve unknown secrets', function (): void {
    $paths = TemporaryInstallation::create(installed: true);

    expect((new Container($paths))->sessions()->resolve('unknown'))->toBeNull();
});
