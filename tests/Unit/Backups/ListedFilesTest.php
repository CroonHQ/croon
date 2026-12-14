<?php

declare(strict_types=1);

use Croon\Backups\ArchivedFile;
use Croon\Backups\BackupFailed;
use Croon\Backups\ListedFiles;
use Croon\Tests\Support\TemporaryInstallation;

it('lists added files and those left out, with names that are not UTF-8 URL-encoded', function (): void {
    $path = TemporaryInstallation::create()->storage('list');
    $listed = new ListedFiles($path, 0);
    $listed->add(new ArchivedFile('schema/models/news.json', 12, str_repeat('a', 64)));
    $listed->skip("media/x/r1/caf\xE9.jpg", 'name_encoding');
    $saved = $listed->bytes();
    $listed->skip('media/y/r1/gone.jpg', 'missing');

    // Reopened at the saved size, the line a failed batch added is gone.
    [$files, $skipped] = (new ListedFiles($path, $saved))->all();

    expect($files)->toEqual([new ArchivedFile('schema/models/news.json', 12, str_repeat('a', 64))])
        ->and($skipped)->toBe([['path' => 'media/x/r1/caf%E9.jpg', 'reason' => 'name_encoding']])
        ->and(fn() => new ListedFiles($path, $saved + 100))->toThrow(BackupFailed::class);
});
