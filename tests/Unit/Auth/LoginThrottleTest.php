<?php

declare(strict_types=1);

use Croon\Auth\LoginThrottle;
use Croon\Container;
use Croon\Tests\Support\FrozenClock;
use Croon\Tests\Support\TemporaryInstallation;

it('blocks a key for the rest of the window after five failures', function (): void {
    $clock = new FrozenClock();
    $throttle = (new Container(TemporaryInstallation::create(installed: true), $clock))->loginThrottle();
    $key = LoginThrottle::key('ada@example.com', '203.0.113.7');

    foreach (range(1, LoginThrottle::MAXIMUM_FAILURES) as $failure) {
        expect($throttle->retryAfter($key))->toBe(0);
        $throttle->recordFailure($key);
    }

    expect($throttle->retryAfter($key))->toBe(900);

    $clock->advance('PT10M');
    expect($throttle->retryAfter($key))->toBe(300);

    $clock->advance('PT5M');
    expect($throttle->retryAfter($key))->toBe(0);
});

it('keeps keys apart by email and address', function (): void {
    expect(LoginThrottle::key('Ada@Example.com ', '203.0.113.7'))->toBe(LoginThrottle::key('ada@example.com', '203.0.113.7'))
        ->and(LoginThrottle::key('ada@example.com', '203.0.113.8'))->not->toBe(LoginThrottle::key('ada@example.com', '203.0.113.7'));
});

it('removes counts older than every window when a new one starts, and keeps the rest', function (): void {
    $clock = new FrozenClock();
    $container = new Container(TemporaryInstallation::create(installed: true), $clock);
    $throttle = $container->loginThrottle();
    $connection = $container->connection();
    $count = fn(): mixed => $connection->fetchValue('SELECT COUNT(*) FROM ' . $connection->table('login_attempts'));

    $throttle->recordFailure(LoginThrottle::key('old@example.com', '203.0.113.1'));
    $clock->advance('PT23H');
    $throttle->recordFailure(LoginThrottle::key('recent@example.com', '203.0.113.2'));
    $clock->advance('PT30M');
    // The first count is now 23 hours 30 minutes old: still inside the longest window, a day.
    $throttle->recordFailure(LoginThrottle::key('new@example.com', '203.0.113.3'));

    expect($count())->toBe(3);

    $clock->advance('PT1H');
    $throttle->recordFailure(LoginThrottle::key('newer@example.com', '203.0.113.4'));

    // The first count is past a day; the other three are not.
    expect($count())->toBe(3);
});
