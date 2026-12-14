<?php

declare(strict_types=1);

namespace Croon\Backups;

/**
 * Why a backup was made, kept with it (in its summary and its manifest) so
 * the list of backups can say so: `manual`, asked for in Settings › Backups
 * or with `backups.create`; `schema`, made by applying schema changes before
 * they changed anything, with how many `changes` were pending; or `restore`,
 * made before restoring another backup, to go back. Backups made before
 * reasons were kept have none.
 */
final readonly class BackupReason
{
    public const string MANUAL = 'manual';

    public const string SCHEMA = 'schema';

    public const string RESTORE = 'restore';

    private function __construct(
        public string $kind,
        public ?int $changes = null,
    ) {}

    public static function manual(): self
    {
        return new self(self::MANUAL);
    }

    /**
     * Before applying `$changes` pending schema changes (none when only
     * migrations or seeders were pending).
     */
    public static function schemaApply(int $changes): self
    {
        return new self(self::SCHEMA, max(0, $changes));
    }

    public static function beforeRestore(): self
    {
        return new self(self::RESTORE);
    }

    /**
     * The reason `toArray()` wrote, or null for none or one this Croon does not know.
     */
    public static function fromArray(mixed $data): ?self
    {
        $kind = is_array($data) ? $data['kind'] ?? null : null;
        $changes = is_array($data) ? $data['changes'] ?? null : null;

        return match ($kind) {
            self::MANUAL => self::manual(),
            self::SCHEMA => self::schemaApply(is_int($changes) ? $changes : 0),
            self::RESTORE => self::beforeRestore(),
            default => null,
        };
    }

    /**
     * @return array{kind: string, changes?: int}
     */
    public function toArray(): array
    {
        return $this->changes === null ? ['kind' => $this->kind] : ['kind' => $this->kind, 'changes' => $this->changes];
    }
}
