<?php

declare(strict_types=1);

use Croon\Sync\SyncCursor;

it('round-trips a cursor as URL-safe text', function (): void {
    $snapshot = new SyncCursor('019a8b7c-0000-7000-8000-000000000000', 7, 42, 'hash', 'ca', true, '019a8b7c-0000-7000-8000-000000000000');
    $changes = new SyncCursor('019a8b7c-0000-7000-8000-000000000000', 7, 43, 'hash', 'en', false);

    expect($snapshot->encode())->toMatch('/^[A-Za-z0-9_-]+$/')
        ->and(SyncCursor::decode($snapshot->encode()))->toEqual($snapshot)
        ->and(SyncCursor::decode($changes->encode()))->toEqual($changes)
        ->and(SyncCursor::decode($changes->encode())?->inSnapshot())->toBeFalse();
});

it('refuses text that is not a cursor', function (string $text): void {
    expect(SyncCursor::decode($text))->toBeNull();
})->with([
    'empty' => [''],
    'not base64' => ['not a cursor!'],
    'not JSON' => [rtrim(strtr(base64_encode('nope'), '+/', '-_'), '=')],
    'another version' => [rtrim(strtr(base64_encode('{"v":2,"i":"x","e":1,"p":1,"h":"x","l":"ca","d":false}'), '+/', '-_'), '=')],
    'negative position' => [rtrim(strtr(base64_encode('{"v":1,"i":"x","e":1,"p":-1,"h":"x","l":"ca","d":false}'), '+/', '-_'), '=')],
    'no epoch' => [rtrim(strtr(base64_encode('{"v":1,"i":"x","p":1,"h":"x","l":"ca","d":false}'), '+/', '-_'), '=')],
    'bad record ID' => [rtrim(strtr(base64_encode('{"v":1,"i":"x","e":1,"p":1,"h":"x","l":"ca","d":false,"s":"../x"}'), '+/', '-_'), '=')],
]);
