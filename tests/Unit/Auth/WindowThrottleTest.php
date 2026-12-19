<?php

declare(strict_types=1);

use Croon\Auth\WindowThrottle;
use Croon\Container;
use Croon\Tests\Support\FrozenClock;
use Croon\Tests\Support\TemporaryInstallation;

it('counts an attempt before answering, and starts again once the window has passed', function (): void {
    $clock = new FrozenClock();
    $throttle = new WindowThrottle((new Container(TemporaryInstallation::create(installed: true), $clock))->connection(), $clock);

    foreach (range(1, 3) as $attempt) {
        expect($throttle->attempt('forms:203.0.113.7', 3, 600))->toBeNull();
    }

    expect($throttle->attempt('forms:203.0.113.7', 3, 600))->toBe(600)
        ->and($throttle->attempt('forms:203.0.113.8', 3, 600))->toBeNull();

    $clock->advance('PT4M');
    expect($throttle->attempt('forms:203.0.113.7', 3, 600))->toBe(360);

    $clock->advance('PT6M');
    // The attempt that starts the new window is its first: two more pass, the fourth waits.
    expect($throttle->attempt('forms:203.0.113.7', 3, 600))->toBeNull()
        ->and($throttle->attempt('forms:203.0.113.7', 3, 600))->toBeNull()
        ->and($throttle->attempt('forms:203.0.113.7', 3, 600))->toBeNull()
        ->and($throttle->attempt('forms:203.0.113.7', 3, 600))->toBe(600);
});
