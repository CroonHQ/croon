<?php

declare(strict_types=1);

namespace Croon\Previews;

use Croon\Database\SettingsTable;

/**
 * Where the site starts a preview (`previews.entryUrl` in the `settings`
 * table): the address of its preview route, which receives the record to
 * show and a preview credential. It belongs to the installation, since
 * each environment has its own site; without it, nothing offers previews.
 */
final readonly class PreviewSettings
{
    private const string ENTRY_URL = 'previews.entryUrl';

    public function __construct(private SettingsTable $table) {}

    public function entryUrl(): ?string
    {
        $value = $this->table->read([self::ENTRY_URL])[self::ENTRY_URL] ?? null;

        return is_string($value) && PreviewEntry::isValid($value) ? $value : null;
    }

    public function saveEntryUrl(?string $url, string $actorId): void
    {
        $this->table->write(self::ENTRY_URL, $url, $actorId);
    }
}
