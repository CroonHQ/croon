<?php

declare(strict_types=1);

namespace Croon\Sync;

use JsonException;

/**
 * Where a sync client stands, handed back as an opaque text: the change log
 * position it has seen, the schema's hash then, the language and version it
 * reads, and, while the first full listing is under way, the last record ID
 * it listed; and the installation and change log (`epoch`) it belongs to,
 * so a cursor from another installation or from before a restore is never
 * read as a position in this log. The client only stores and returns it;
 * nothing in it grants access, which the request's content token decides.
 */
final readonly class SyncCursor
{
    private const int VERSION = 1;

    /**
     * @param  int  $position  the change log position seen; during a full listing, the one it started at
     * @param  string|null  $snapshotAfter  during a full listing, the last record ID listed ('' before the first)
     */
    public function __construct(
        public string $installationId,
        public int $epoch,
        public int $position,
        public string $schemaHash,
        public string $locale,
        public bool $preview,
        public ?string $snapshotAfter = null,
    ) {}

    public function inSnapshot(): bool
    {
        return $this->snapshotAfter !== null;
    }

    public function encode(): string
    {
        $data = ['v' => self::VERSION, 'i' => $this->installationId, 'e' => $this->epoch, 'p' => $this->position, 'h' => $this->schemaHash, 'l' => $this->locale, 'd' => $this->preview];

        if ($this->snapshotAfter !== null) {
            $data['s'] = $this->snapshotAfter;
        }

        return rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    }

    /**
     * The cursor a text encodes, or null when it is not one.
     */
    public static function decode(string $text): ?self
    {
        if ($text === '' || strlen($text) > 500 || preg_match('/^[A-Za-z0-9_-]+$/D', $text) !== 1) {
            return null;
        }

        $json = base64_decode(strtr($text, '-_', '+/'), true);

        try {
            $data = is_string($json) ? json_decode($json, true, 4, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data) || ($data['v'] ?? null) !== self::VERSION) {
            return null;
        }

        $installation = $data['i'] ?? null;
        $epoch = $data['e'] ?? null;
        $position = $data['p'] ?? null;
        $hash = $data['h'] ?? null;
        $locale = $data['l'] ?? null;
        $preview = $data['d'] ?? null;
        $after = $data['s'] ?? null;

        if (! is_string($installation) || ! is_int($epoch) || ! is_int($position) || $position < 0 || ! is_string($hash) || ! is_string($locale) || ! is_bool($preview)) {
            return null;
        }

        if ($after !== null && (! is_string($after) || ($after !== '' && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $after) !== 1))) {
            return null;
        }

        return new self($installation, $epoch, $position, $hash, $locale, $preview, $after);
    }
}
