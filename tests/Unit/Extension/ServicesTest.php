<?php

declare(strict_types=1);

use Croon\Auth\WindowThrottle;
use Croon\Extension\SecretSigner;
use Croon\Paths;
use Croon\Tests\Support\FrozenClock;
use Croon\Tests\Support\TemporaryInstallation;

/**
 * The throttle of public endpoints on an installed installation's
 * database, at `$clock`'s time.
 */
function servicesThrottle(Paths $paths, FrozenClock $clock): WindowThrottle
{
    return new WindowThrottle(testContainer($paths)->connection(), $clock);
}

it('counts attempts in the window each call names, apart from sign-ins', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $clock = new FrozenClock();
    $throttle = servicesThrottle($paths, $clock);
    $throttle->hit('contact|1.2.3.4');
    $throttle->hit('contact|1.2.3.4');
    $held = $throttle->retryAfter('contact|1.2.3.4', 2, 600);
    $clock->advance('PT5M');
    $later = $throttle->retryAfter('contact|1.2.3.4', 2, 600);
    $clock->advance('PT6M');

    expect($held)->toBe(600)
        ->and($later)->toBe(300)
        ->and($throttle->retryAfter('contact|1.2.3.4', 2, 600))->toBeNull()
        ->and($throttle->retryAfter('contact|5.6.7.8', 2, 600))->toBeNull()
        ->and(testContainer($paths)->loginThrottle()->retryAfter('contact|1.2.3.4', 1))->toBe(0);

    $throttle->hit('contact|1.2.3.4');

    expect($throttle->retryAfter('contact|1.2.3.4', 2, 600))->toBeNull();
});

it('signs texts so that only this installation verifies them, until they expire', function (): void {
    $clock = new FrozenClock();
    $signer = new SecretSigner(str_repeat('a', 64), $clock);
    $signature = $signer->sign('files/abc', 300);
    $expires = explode('.', $signature)[0];

    expect($signer->verify('files/abc', $signature))->toBeTrue()
        ->and($signer->verify('files/abd', $signature))->toBeFalse()
        ->and($signer->verify('files/abc', ((int) $expires + 1000) . substr($signature, strlen($expires))))->toBeFalse()
        ->and((new SecretSigner(str_repeat('b', 64), $clock))->verify('files/abc', $signature))->toBeFalse()
        ->and($signer->verify('files/abc', 'not a signature'))->toBeFalse();

    $clock->advance('PT6M');

    expect($signer->verify('files/abc', $signature))->toBeFalse();
});

it('removes counts older than a day as new ones start', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $clock = new FrozenClock();
    $throttle = servicesThrottle($paths, $clock);
    $throttle->hit('old');
    $clock->advance('P2D');
    $throttle->hit('new');
    $throttle->hit('new');

    expect(testContainer($paths)->connection()->fetchValue('SELECT COUNT(*) FROM croon_login_attempts'))->toBe(1)
        ->and($throttle->retryAfter('new', 2, 999_999))->toBe(86_400);
});
