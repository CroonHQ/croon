<?php

declare(strict_types=1);

use Croon\Tests\Support\FakeRelease;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Update\ReleaseKeys;
use Croon\Update\ReleaseManifest;
use Croon\Update\ReleaseSignature;
use Croon\Update\UpdateFailed;

/**
 * The reason `$verify` fails with.
 */
function updateFailure(Closure $verify): string
{
    try {
        $verify();
    } catch (UpdateFailed $exception) {
        return $exception->reason;
    }

    return 'none';
}

function signedRelease(string $version = '9.1.0'): FakeRelease
{
    return FakeRelease::build(TemporaryInstallation::create()->storage('release'), $version, [
        'index.php' => "<?php echo 'new';\n",
        'src/Application.php' => "<?php // {$version}\n",
    ]);
}

it('verifies a manifest signed by a trusted key', function (): void {
    $release = signedRelease();
    $manifest = (new ReleaseSignature([$release->publicKey]))->verify($release->envelope);

    expect($manifest->version)->toBe('9.1.0')
        ->and($manifest->files)->toHaveKeys(['index.php', 'src/Application.php'])
        ->and($manifest->archiveSha256)->toBe(hash_file('sha256', $release->archive));
});

it('accepts any of several trusted keys', function (): void {
    $release = signedRelease();
    $other = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());

    expect((new ReleaseSignature([$other, $release->publicKey]))->verify($release->envelope)->version)->toBe('9.1.0');
});

it('refuses a manifest signed by another key', function (): void {
    $release = signedRelease();
    $other = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());

    expect(updateFailure(fn() => (new ReleaseSignature([$other]))->verify($release->envelope)))->toBe('signature_invalid');
});

it('refuses a manifest whose payload changed after signing', function (): void {
    $release = signedRelease();
    $envelope = json_decode($release->envelope, true, 512, JSON_THROW_ON_ERROR);
    assert(is_array($envelope) && is_string($envelope['payload']));
    $envelope['payload'] = str_replace('9.1.0', '9.2.0', $envelope['payload']);
    $tampered = json_encode($envelope, JSON_THROW_ON_ERROR);

    expect(updateFailure(fn() => (new ReleaseSignature([$release->publicKey]))->verify($tampered)))->toBe('signature_invalid');
});

it('refuses anything that is not a signed envelope', function (string $envelope): void {
    $key = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());

    expect(updateFailure(fn() => (new ReleaseSignature([$key]))->verify($envelope)))->toBe('manifest_invalid');
})->with([
    'not JSON' => ['nope'],
    'unsigned payload' => ['{"format":1,"payload":"{}"}'],
    'short signature' => ['{"format":1,"payload":"{}","signature":"AAAA"}'],
    'unknown format' => ['{"format":2,"payload":"{}","signature":"' . str_repeat('A', 88) . '"}'],
]);

it('trusts the release owner\'s key only, and nothing without a key', function (): void {
    $release = signedRelease();

    expect(ReleaseKeys::trusted())->toBe([base64_decode(ReleaseKeys::PUBLIC_KEYS[0], true)])
        ->and(updateFailure(fn() => (new ReleaseSignature(ReleaseKeys::trusted()))->verify($release->envelope)))->toBe('signature_invalid')
        ->and(updateFailure(fn() => (new ReleaseSignature([]))->verify($release->envelope)))->toBe('no_release_key')
        ->and(ReleaseKeys::trusted([base64_encode($release->publicKey), 'not a key']))->toContain($release->publicKey);
});

it('refuses manifests that name unsafe files or versions', function (array $change): void {
    $payload = json_decode(signedRelease()->manifest->toPayload(), true, 512, JSON_THROW_ON_ERROR);
    assert(is_array($payload));

    expect(updateFailure(fn() => ReleaseManifest::fromPayload(json_encode(array_replace($payload, $change), JSON_THROW_ON_ERROR))))->toBe('manifest_invalid');
})->with([
    'climbing path' => [['files' => ['../config.php' => [str_repeat('a', 64), 1]]]],
    'absolute path' => [['files' => ['/etc/passwd' => [str_repeat('a', 64), 1]]]],
    'dot segment' => [['files' => ['src/./a.php' => [str_repeat('a', 64), 1]]]],
    'bad checksum' => [['files' => ['index.php' => ['abc', 1]]]],
    'no files' => [['files' => []]],
    'bad version' => [['version' => 'v1']],
    'other product' => [['product' => 'wordpress']],
    'archive path' => [['archive' => ['file' => '../x.zip', 'bytes' => 1, 'sha256' => str_repeat('a', 64)]]],
    'contract that is no number' => [['contract' => '1']],
    'negative contract' => [['contract' => -1]],
]);

it('names the contract a release offers, its major version for manifests made before contracts', function (): void {
    $payload = json_decode(signedRelease('3.4.0')->manifest->toPayload(), true, 512, JSON_THROW_ON_ERROR);
    assert(is_array($payload));
    unset($payload['contract']);

    expect(json_decode(signedRelease('3.4.0')->manifest->toPayload(), true, 512, JSON_THROW_ON_ERROR))->toMatchArray(['contract' => 3])
        ->and(ReleaseManifest::fromPayload(json_encode($payload, JSON_THROW_ON_ERROR))->contract)->toBe(3)
        ->and(ReleaseManifest::fromPayload(json_encode($payload + ['contract' => 2], JSON_THROW_ON_ERROR))->contract)->toBe(2);
});

it('compares versions as semver', function (): void {
    $manifest = signedRelease('1.2.0')->manifest;

    expect($manifest->isNewerThan('1.1.9'))->toBeTrue()
        ->and($manifest->isNewerThan('1.2.0'))->toBeFalse()
        ->and($manifest->isNewerThan('1.2.0-dev'))->toBeTrue()
        ->and($manifest->isNewerThan('2.0.0'))->toBeFalse();
});
