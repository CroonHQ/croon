<?php

declare(strict_types=1);

use Croon\Support\Uuid;

it('generates valid version 7 identifiers', function (): void {
    $uuid = Uuid::v7();

    expect($uuid)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});

it('orders identifiers by creation time', function (): void {
    $first = Uuid::v7();
    usleep(2000);

    expect(strcmp($first, Uuid::v7()))->toBeLessThan(0);
});
