<?php

declare(strict_types=1);

use Croon\Users\PasswordHasher;

it('checks a password against its hash', function (): void {
    $passwords = new PasswordHasher(TEST_PASSWORD_COST);
    $hash = $passwords->hash(TEST_PASSWORD);

    expect($passwords->verify(TEST_PASSWORD, $hash))->toBeTrue()
        ->and($passwords->verify('another password', $hash))->toBeFalse();
});

it('hashes at the cost it is given', function (): void {
    expect(password_get_info((new PasswordHasher(TEST_PASSWORD_COST))->hash(TEST_PASSWORD))['options'])
        ->toBe(['cost' => TEST_PASSWORD_COST]);
});

it('asks to rehash a hash made at another cost', function (): void {
    $hash = (new PasswordHasher(TEST_PASSWORD_COST))->hash(TEST_PASSWORD);

    expect((new PasswordHasher(TEST_PASSWORD_COST))->needsRehash($hash))->toBeFalse()
        ->and((new PasswordHasher(TEST_PASSWORD_COST + 1))->needsRehash($hash))->toBeTrue()
        ->and((new PasswordHasher())->needsRehash($hash))->toBeTrue();
});
