<?php

declare(strict_types=1);

namespace Croon\Tests\Support;

use Croon\Media\Download;
use Croon\Media\FileDownloader;

/**
 * A downloader that answers from a map of URLs instead of the network,
 * and records what was asked: a string is the file (200), an int a status
 * without a body, and a `Download` is answered as it is (a redirect, or an
 * error). A URL it does not know answers 404.
 */
final class FakeFileDownloader implements FileDownloader
{
    /** @var list<array{url: string, address: string, maxBytes: int, timeout: int}> */
    public array $requests = [];

    /**
     * @param  array<string, string|int|Download>  $answers
     */
    public function __construct(public array $answers = []) {}

    public function download(string $url, string $address, string $path, int $maxBytes, int $timeoutSeconds): Download
    {
        $this->requests[] = ['url' => $url, 'address' => $address, 'maxBytes' => $maxBytes, 'timeout' => $timeoutSeconds];
        $answer = $this->answers[$url] ?? 404;

        if ($answer instanceof Download) {
            return $answer;
        }

        if (is_int($answer)) {
            return new Download($answer);
        }

        if (strlen($answer) > $maxBytes) {
            return new Download(null, error: 'too_large');
        }

        file_put_contents($path, $answer);

        return new Download(200);
    }
}
