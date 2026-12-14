<?php

declare(strict_types=1);

use Croon\Packages\PasswordBox;

it('seals with a key derived from the password and opens only with the same one', function (): void {
    $box = PasswordBox::create();
    $sealed = PasswordBox::seal('{"users":[]}', $box->key('a long package password'));
    $again = PasswordBox::fromArray($box->toArray()) ?? throw new LogicException('The box does not read back.');

    expect($box->toArray())->toMatchArray(['algorithm' => 'argon2id13+xsalsa20poly1305', 'opsLimit' => 2, 'memLimit' => 67_108_864])
        ->and(PasswordBox::open($sealed, $again->key('a long package password')))->toBe('{"users":[]}')
        ->and(PasswordBox::open($sealed, $again->key('another long password')))->toBeNull()
        ->and(PasswordBox::open(substr($sealed, 0, -1) . ~$sealed[-1], $again->key('a long package password')))->toBeNull()
        ->and(PasswordBox::open('short', $again->key('a long package password')))->toBeNull()
        ->and(PasswordBox::seal('same', $again->key('a long package password')))->not->toBe(PasswordBox::seal('same', $again->key('a long package password')));
});

it('reads only boxes of its algorithm, with a cost a server can afford', function (): void {
    $box = PasswordBox::create()->toArray();

    expect(PasswordBox::fromArray([...$box, 'algorithm' => 'aes']))->toBeNull()
        ->and(PasswordBox::fromArray([...$box, 'salt' => base64_encode('short')]))->toBeNull()
        ->and(PasswordBox::fromArray([...$box, 'opsLimit' => 100]))->toBeNull()
        ->and(PasswordBox::fromArray([...$box, 'memLimit' => 4_294_967_296]))->toBeNull()
        ->and(PasswordBox::fromArray($box))->not->toBeNull();
});
