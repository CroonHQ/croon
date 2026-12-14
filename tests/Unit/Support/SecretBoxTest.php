<?php

declare(strict_types=1);

use Croon\Support\SecretBox;

it('encrypts so only the same installation, purpose, and place can read', function (): void {
    $box = new SecretBox(str_repeat('a', 64), 'webhooks');
    $stored = $box->encrypt('signing secret', 'webhooks/secret/1');

    expect($stored)->not->toContain('signing secret')
        ->and($stored)->toStartWith('s3:')
        ->and($box->encrypt('signing secret', 'webhooks/secret/1'))->not->toBe($stored)
        ->and($box->decrypt($stored, 'webhooks/secret/1'))->toBe('signing secret')
        ->and($box->decrypt($stored, 'webhooks/secret/2'))->toBeNull()
        ->and($box->decrypt($stored, 'webhooks/headers/1'))->toBeNull()
        ->and((new SecretBox(str_repeat('b', 64), 'webhooks'))->decrypt($stored, 'webhooks/secret/1'))->toBeNull()
        ->and((new SecretBox(str_repeat('a', 64), 'other'))->decrypt($stored, 'webhooks/secret/1'))->toBeNull();
});

it('reads what OpenSSL encrypted, bound to its place, and refuses altered text', function (): void {
    $box = new SecretBox(str_repeat('a', 64), 'webhooks');
    $key = hash_hkdf('sha256', str_repeat('a', 64), 32, 'croon:webhooks');
    $iv = random_bytes(12);
    $tag = '';
    $cipher = (string) openssl_encrypt('from openssl', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'webhooks/url/1');
    $stored = 'o3:' . base64_encode($iv . $tag . $cipher);

    expect($box->decrypt($stored, 'webhooks/url/1'))->toBe('from openssl')
        ->and($box->decrypt($stored, 'webhooks/url/2'))->toBeNull()
        ->and($box->decrypt('o3:' . base64_encode($iv . $tag . $cipher . 'x'), 'webhooks/url/1'))->toBeNull()
        ->and($box->decrypt('s3:not base64!', 'webhooks/url/1'))->toBeNull()
        ->and($box->decrypt('x9:' . base64_encode('anything'), 'webhooks/url/1'))->toBeNull();
});

it('still reads the second version, under the key of the former name', function (): void {
    $box = new SecretBox(str_repeat('a', 64), 'webhooks');
    $key = hash_hkdf('sha256', str_repeat('a', 64), 32, 'supercms:webhooks');
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    $iv = random_bytes(12);
    $tag = '';
    $cipher = (string) openssl_encrypt('old openssl', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'webhooks/url/1');
    $sodium = 's2:' . base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt('old sodium', 'webhooks/url/1', $nonce, $key));

    expect($box->decrypt($sodium, 'webhooks/url/1'))->toBe('old sodium')
        ->and($box->decrypt('o2:' . base64_encode($iv . $tag . $cipher), 'webhooks/url/1'))->toBe('old openssl')
        ->and($box->decrypt($sodium, 'webhooks/url/2'))->toBeNull()
        ->and($box->decrypt('s3:' . substr($sodium, 3), 'webhooks/url/1'))->toBeNull();
});

it('still reads the first version, written without a place', function (): void {
    $box = new SecretBox(str_repeat('a', 64), 'webhooks');
    $key = hash_hkdf('sha256', str_repeat('a', 64), 32, 'supercms:webhooks');
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $iv = random_bytes(12);
    $tag = '';
    $cipher = (string) openssl_encrypt('old openssl', 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

    expect($box->decrypt('s1:' . base64_encode($nonce . sodium_crypto_secretbox('old sodium', $nonce, $key)), 'any'))->toBe('old sodium')
        ->and($box->decrypt('o1:' . base64_encode($iv . $tag . $cipher), 'any'))->toBe('old openssl');
});
