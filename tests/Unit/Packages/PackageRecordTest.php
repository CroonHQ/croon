<?php

declare(strict_types=1);

use Croon\Content\Record;
use Croon\Packages\PackageAsset;
use Croon\Packages\PackageRecord;

it('carries a record whole, both versions with their languages, and reads it back', function (): void {
    $record = new Record(
        '019a8b7c-0000-7000-8000-000000000001',
        'm_aaaaaaaaaaaa',
        ['f_aaaaaaaaaaaa' => ['ca' => 'Adéu']],
        ['f_aaaaaaaaaaaa' => ['ca' => 'Hola']],
        '2026-11-20 10:00:00',
        '2026-11-21 11:00:00',
        '2026-11-20 12:00:00',
        null,
        ['ca'],
        'person-a',
        'person-b',
        '2026-11-20 12:00:00',
        2048,
    );
    $line = json_decode((string) json_encode(PackageRecord::toArray($record)), true);

    expect(PackageRecord::toArray($record))->toMatchArray(['createdAt' => '2026-11-20T10:00:00Z', 'position' => 2048])
        ->and(PackageRecord::read($line))->toEqual($record);
});

it('carries the sample mark of a record, written only when it has it', function (): void {
    $record = new Record('019a8b7c-0000-7000-8000-000000000001', 'm_aaaaaaaaaaaa', [], null, '2026-11-20 10:00:00', '2026-11-20 10:00:00', null, sample: true);
    $plain = new Record('019a8b7c-0000-7000-8000-000000000001', 'm_aaaaaaaaaaaa', [], null, '2026-11-20 10:00:00', '2026-11-20 10:00:00', null);

    expect(PackageRecord::toArray($record))->toMatchArray(['sample' => true])
        ->and(PackageRecord::read(json_decode((string) json_encode(PackageRecord::toArray($record)), true))?->sample)->toBeTrue()
        ->and(PackageRecord::toArray($plain))->not->toHaveKey('sample')
        ->and(PackageRecord::read(json_decode((string) json_encode(PackageRecord::toArray($plain)), true))?->sample)->toBeFalse();
});

it('carries whether someone else edited a sample, only on a sample', function (): void {
    $edited = new Record('019a8b7c-0000-7000-8000-000000000001', 'm_aaaaaaaaaaaa', [], null, '2026-11-20 10:00:00', '2026-11-20 10:00:00', null, sample: true, sampleEdited: true);
    $untouched = new Record('019a8b7c-0000-7000-8000-000000000001', 'm_aaaaaaaaaaaa', [], null, '2026-11-20 10:00:00', '2026-11-20 10:00:00', null, sample: true);
    $line = (array) json_decode((string) json_encode(PackageRecord::toArray($edited)), true);

    expect(PackageRecord::toArray($edited))->toMatchArray(['sample' => true, 'sampleEdited' => true])
        ->and(PackageRecord::read($line))->toEqual($edited)
        ->and(PackageRecord::toArray($untouched))->not->toHaveKey('sampleEdited')
        ->and(PackageRecord::read([...$line, 'sample' => false])?->sampleEdited)->toBeFalse()
        ->and(PackageRecord::read([...$line, 'sampleEdited' => 'yes'])?->sampleEdited)->toBeFalse();
});

it('refuses lines that are not records or assets of this format', function (): void {
    $line = PackageRecord::toArray(new Record('019a8b7c-0000-7000-8000-000000000001', 'm_aaaaaaaaaaaa', [], null, '2026-11-20 10:00:00', '2026-11-20 10:00:00', null));
    $asset = ['id' => '019a8b7c-0000-7000-8000-000000000002', 'file' => 'media/019a8b7c-0000-7000-8000-000000000002/photo.jpg', 'name' => 'Photo.jpg', 'alt' => [], 'title' => [], 'focalPoint' => null, 'folderId' => null, 'hash' => str_repeat('a', 64)];

    expect(PackageRecord::read([...$line, 'id' => '1']))->toBeNull()
        ->and(PackageRecord::read([...$line, 'position' => '1']))->toBeNull()
        ->and(PackageRecord::read([...$line, 'draft' => ['locales' => null, 'values' => [1, 2]]]))->toBeNull()
        ->and(PackageRecord::read([...$line, 'createdAt' => '2026-11-20 10:00:00']))->toBeNull()
        ->and(PackageAsset::read($asset))->not->toBeNull()
        ->and(PackageAsset::read([...$asset, 'file' => 'media/019a8b7c-0000-7000-8000-000000000002/../../config.php']))->toBeNull()
        ->and(PackageAsset::read([...$asset, 'file' => 'schema/project.json']))->toBeNull()
        ->and(PackageAsset::read([...$asset, 'hash' => 'x']))->toBeNull();
});
