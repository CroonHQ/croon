<?php

declare(strict_types=1);

use Croon\Tests\Support\FakeHttp;
use Croon\Update\ReleaseFeed;

it('reads the latest release with links relative to the feed', function (): void {
    $release = ReleaseFeed::parse('{"product":"croon","latest":{"version":"1.0.0","manifest":"croon-1.0.0.json","archive":"/files/croon-1.0.0.zip"}}', 'https://updates.example.com/croon/stable.json')->latest;

    expect($release->version)->toBe('1.0.0')
        ->and($release->manifestUrl)->toBe('https://updates.example.com/croon/croon-1.0.0.json')
        ->and($release->archiveUrl)->toBe('https://updates.example.com/files/croon-1.0.0.zip');
});

it('keeps absolute links and refuses other schemes', function (): void {
    expect(ReleaseFeed::resolve('https://a.example/feed.json', 'https://cdn.example/x.zip'))->toBe('https://cdn.example/x.zip')
        ->and(fn() => ReleaseFeed::resolve('https://a.example/feed.json', 'file:///etc/passwd'))->toThrow(Croon\Update\UpdateFailed::class)
        ->and(fn() => ReleaseFeed::resolve('https://a.example/feed.json', '//evil.example/x.zip'))->toThrow(Croon\Update\UpdateFailed::class);
});

it('reports feeds that cannot be read', function (string|int $answer, string $reason): void {
    $http = new FakeHttp(['https://feed.example/stable.json' => $answer]);

    try {
        (new ReleaseFeed($http))->read('https://feed.example/stable.json');
        $failure = 'none';
    } catch (Croon\Update\UpdateFailed $exception) {
        $failure = $exception->reason;
    }

    expect($failure)->toBe($reason);
})->with([
    'missing' => [404, 'feed_unavailable'],
    'not JSON' => ['<html>', 'feed_invalid'],
    'no release' => ['{"product":"croon"}', 'feed_invalid'],
    'bad version' => ['{"product":"croon","latest":{"version":"latest","manifest":"a","archive":"b"}}', 'feed_invalid'],
    'a major that is not its release’s' => ['{"product":"croon","latest":{"version":"1.0.0","manifest":"a","archive":"b"},"majors":{"0":{"version":"1.0.1","manifest":"a","archive":"b"}}}', 'feed_invalid'],
]);

it('offers the latest release of the major Pro was made for, and names a newer one', function (): void {
    $feed = ReleaseFeed::parse(json_encode([
        'product' => 'croon',
        'latest' => ['version' => '2.0.0', 'manifest' => 'croon-2.0.0.json', 'archive' => 'croon-2.0.0.zip'],
        'majors' => [
            '1' => ['version' => '1.4.2', 'manifest' => 'croon-1.4.2.json', 'archive' => 'croon-1.4.2.zip'],
            '2' => ['version' => '2.0.0', 'manifest' => 'croon-2.0.0.json', 'archive' => 'croon-2.0.0.zip'],
        ],
    ], JSON_THROW_ON_ERROR), 'https://updates.example.com/stable.json');

    expect($feed->offered(null)?->version)->toBe('2.0.0')
        ->and($feed->heldBack(null))->toBeNull()
        ->and($feed->offered(1)?->version)->toBe('1.4.2')
        ->and($feed->offered(1)?->manifestUrl)->toBe('https://updates.example.com/croon-1.4.2.json')
        ->and($feed->heldBack(1)?->version)->toBe('2.0.0')
        ->and($feed->offered(2)?->version)->toBe('2.0.0')
        ->and($feed->heldBack(2))->toBeNull()
        ->and($feed->offered(0))->toBeNull()
        ->and($feed->heldBack(0)?->version)->toBe('2.0.0');
});

it('reads a feed without majors as naming only its latest’s', function (): void {
    $feed = ReleaseFeed::parse('{"product":"croon","latest":{"version":"0.5.1","manifest":"a.json","archive":"a.zip"}}', 'https://updates.example.com/stable.json');

    expect(array_keys($feed->majors))->toBe([0])
        ->and($feed->offered(0)?->version)->toBe('0.5.1');
});

it('finds the single-file installer beside the feed', function (): void {
    expect(ReleaseFeed::installerUrl('https://updates.example.com/croon/stable.json'))->toBe('https://updates.example.com/croon/install.php')
        ->and(ReleaseFeed::installerUrl('https://releases.croon.dev/stable.json'))->toBe('https://releases.croon.dev/install.php')
        ->and(ReleaseFeed::installerUrl('/srv/releases/stable.json'))->toBeNull();
});
