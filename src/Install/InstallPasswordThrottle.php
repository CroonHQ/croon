<?php

declare(strict_types=1);

namespace Croon\Install;

use Croon\Auth\LoginThrottle;
use Croon\Paths;
use DateInterval;
use DateTimeImmutable;
use JsonException;

/**
 * Slows down guessing a package's password in the installer
 * (`InstallPackages`) as signing in is slowed down: after
 * `LoginThrottle::MAXIMUM_FAILURES` wrong passwords from
 * one address, further attempts wait out `LoginThrottle::WINDOW`. There is
 * no database before the installation, so failures are kept in
 * `storage/install-attempts.json`, never served, by a hash of the address.
 */
final readonly class InstallPasswordThrottle
{
    public const string FILE = 'install-attempts.json';

    public function __construct(private Paths $paths) {}

    /**
     * Seconds `$clientAddress` must wait before trying a password again; 0 when it may.
     */
    public function retryAfter(string $clientAddress, DateTimeImmutable $now): int
    {
        $entry = $this->read()[self::key($clientAddress)] ?? null;

        if ($entry === null || $entry['failures'] < LoginThrottle::MAXIMUM_FAILURES) {
            return 0;
        }

        return max(0, $this->windowEnd($entry['since']) - $now->getTimestamp());
    }

    public function recordFailure(string $clientAddress, DateTimeImmutable $now): void
    {
        $this->update(function (array $entries) use ($clientAddress, $now): array {
            $key = self::key($clientAddress);
            $entries = array_filter($entries, fn(array $entry): bool => $this->windowEnd($entry['since']) > $now->getTimestamp());
            $entry = $entries[$key] ?? null;
            $entries[$key] = $entry === null || $this->windowEnd($entry['since']) <= $now->getTimestamp()
                ? ['failures' => 1, 'since' => $now->getTimestamp()]
                : ['failures' => $entry['failures'] + 1, 'since' => $entry['since']];

            return $entries;
        });
    }

    public function clear(string $clientAddress): void
    {
        $this->update(static function (array $entries) use ($clientAddress): array {
            unset($entries[self::key($clientAddress)]);

            return $entries;
        });
    }

    private static function key(string $clientAddress): string
    {
        return hash('sha256', 'install-password|' . $clientAddress);
    }

    private function windowEnd(int $since): int
    {
        return (new DateTimeImmutable('@' . $since))->add(new DateInterval(LoginThrottle::WINDOW))->getTimestamp();
    }

    /**
     * @return array<string, array{failures: int, since: int}>
     */
    private function read(): array
    {
        $path = $this->paths->storage(self::FILE);

        return is_file($path) ? self::decode((string) file_get_contents($path)) : [];
    }

    /**
     * Changes the entries under an exclusive lock on the file.
     *
     * @param  callable(array<string, array{failures: int, since: int}>): array<string, array{failures: int, since: int}>  $change
     */
    private function update(callable $change): void
    {
        $file = @fopen($this->paths->storage(self::FILE), 'c+');

        if ($file === false) {
            return;
        }

        try {
            flock($file, LOCK_EX);
            $entries = $change(self::decode((string) stream_get_contents($file)));
            ftruncate($file, 0);
            rewind($file);
            fwrite($file, json_encode((object) $entries, JSON_THROW_ON_ERROR));
        } finally {
            fclose($file);
        }
    }

    /**
     * @return array<string, array{failures: int, since: int}>
     */
    private static function decode(string $contents): array
    {
        try {
            $data = $contents === '' ? [] : json_decode($contents, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        $entries = [];

        foreach (is_array($data) ? $data : [] as $key => $entry) {
            if (is_array($entry) && is_int($entry['failures'] ?? null) && is_int($entry['since'] ?? null)) {
                $entries[(string) $key] = ['failures' => $entry['failures'], 'since' => $entry['since']];
            }
        }

        return $entries;
    }
}
