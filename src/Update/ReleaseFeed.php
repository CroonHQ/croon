<?php

declare(strict_types=1);

namespace Croon\Update;

use Croon\Extension\Contract;
use JsonException;

/**
 * A release channel: a JSON file that names the latest release and where
 * its manifest and archive are, absolute or relative to the feed, and the
 * latest release of each major version (`majors`, by major; a feed
 * without it names only the latest's):
 *
 *     {"product": "croon", "latest": {"version": "2.0.0",
 *      "manifest": "croon-2.0.0.json", "archive": "croon-2.0.0.zip"},
 *      "majors": {"1": {"version": "1.9.3", ...}, "2": {"version": "2.0.0", ...}}}
 *
 * The feed itself is not signed: what it points to is trusted only once
 * the manifest's signature verifies and the archive matches it. The
 * single-file installer is published beside the feed (`install.php`).
 */
final readonly class ReleaseFeed
{
    /**
     * Where releases are published: a static site the
     * release owner controls, served over HTTPS.
     */
    public const string DEFAULT_URL = 'https://releases.croon.dev/stable.json';

    /** The single-file installer's name, published beside the feed. */
    public const string INSTALLER = 'install.php';

    /** The largest feed read: a feed names one release per major version. */
    public const int MAX_BYTES = 65_536;

    public function __construct(private HttpClient $http) {}

    /**
     * @throws UpdateFailed `unreachable`, `too_large`, `feed_unavailable`, or `feed_invalid`
     */
    public function read(string $feedUrl): FeedReleases
    {
        $response = $this->http->get($feedUrl, self::MAX_BYTES);

        if (! $response->isOk()) {
            throw new UpdateFailed('feed_unavailable', sprintf('The release feed answered HTTP %d.', $response->status));
        }

        return self::parse($response->body, $feedUrl);
    }

    /**
     * @throws UpdateFailed `feed_invalid`
     */
    public static function parse(string $json, string $feedUrl): FeedReleases
    {
        try {
            $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UpdateFailed('feed_invalid', 'The release feed is not JSON.', $exception);
        }

        $data = is_array($data) && ($data['product'] ?? null) === ReleaseManifest::PRODUCT ? $data : [];
        $latest = self::release($data['latest'] ?? null, $feedUrl)
            ?? throw new UpdateFailed('feed_invalid', 'The release feed does not name its latest release.');
        $majors = [Contract::of($latest->version) => $latest];

        foreach (is_array($data['majors'] ?? null) ? $data['majors'] : [] as $major => $entry) {
            $release = self::release($entry, $feedUrl);

            if ($release === null || (string) Contract::of($release->version) !== (string) $major) {
                throw new UpdateFailed('feed_invalid', sprintf('The release feed names no valid latest release of major version %s.', $major));
            }

            $majors[(int) $major] ??= $release;
        }

        return new FeedReleases($latest, $majors);
    }

    /**
     * One release a feed names, with its links made absolute, or null
     * when it is not one; the license service names Pro's the same way.
     *
     * @throws UpdateFailed `feed_invalid` for a link that cannot be fetched
     */
    public static function release(mixed $entry, string $feedUrl): ?FeedRelease
    {
        $version = is_array($entry) ? ($entry['version'] ?? null) : null;
        $manifest = is_array($entry) ? ($entry['manifest'] ?? null) : null;
        $archive = is_array($entry) ? ($entry['archive'] ?? null) : null;

        if (! is_string($version) || ! ReleaseManifest::isVersion($version) || ! is_string($manifest) || ! is_string($archive)) {
            return null;
        }

        return new FeedRelease($version, self::resolve($feedUrl, $manifest), self::resolve($feedUrl, $archive));
    }

    /**
     * Where the single-file installer of the feed's releases is
     * downloaded, or null when the feed's address is not a web address.
     */
    public static function installerUrl(string $feedUrl): ?string
    {
        try {
            return self::resolve($feedUrl, self::INSTALLER);
        } catch (UpdateFailed) {
            return null;
        }
    }

    /**
     * `$reference` as an absolute URL: as it is when it has a scheme,
     * otherwise next to the feed (or from its host's root, with a leading `/`).
     *
     * @throws UpdateFailed `feed_invalid`
     */
    public static function resolve(string $feedUrl, string $reference): string
    {
        if (preg_match('#^https?://\S+$#iD', $reference) === 1) {
            return $reference;
        }

        if ($reference === '' || preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:|^//|\s#', $reference) === 1 || preg_match('#^(https?://[^/?\#]+)([^?\#]*)#i', $feedUrl, $base) !== 1) {
            throw new UpdateFailed('feed_invalid', sprintf('The release feed links to "%s", which cannot be fetched.', $reference));
        }

        return str_starts_with($reference, '/')
            ? $base[1] . $reference
            : $base[1] . substr($base[2], 0, (int) strrpos($base[2], '/')) . '/' . $reference;
    }
}
