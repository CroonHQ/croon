<?php

declare(strict_types=1);

use Croon\Operations\OperationLog;

it('redacts secret values at any depth', function (): void {
    expect(OperationLog::redact([
        'name' => 'Agent',
        'Password' => 'hunter2',
        'nested' => ['secret' => 's', 'API_KEY' => 'k', 'list' => [['token' => 't', 'title' => 'kept']]],
    ]))->toBe([
        'name' => 'Agent',
        'Password' => '[redacted]',
        'nested' => ['secret' => '[redacted]', 'API_KEY' => '[redacted]', 'list' => [['token' => '[redacted]', 'title' => 'kept']]],
    ]);
});

it('keeps keys that only mention a secret word', function (): void {
    expect(OperationLog::redact(['tokenId' => 'x', 'passwordHint' => 'y']))->toBe(['tokenId' => 'x', 'passwordHint' => 'y']);
});
