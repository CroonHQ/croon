<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Database\SettingsTable;
use Croon\Support\SecretBox;
use LogicException;

/**
 * A package's settings in the `settings` table, as rows of their own:
 * `ext/<package>/<name>` for values, `ext/<package>/secret/<name>` for
 * secrets, encrypted with the installation's secret and bound to their
 * row. Export packages carry only the project settings they name, so
 * these never travel in one; backups keep them, as they keep the
 * database.
 */
final readonly class StoredSettings implements ExtensionSettings
{
    /** What a package names a setting with: letters, digits, `.`, `_`, and `-`. */
    private const string NAME = '/^[A-Za-z0-9_.-]+$/D';

    /** The longest row name the table keeps. */
    private const int MAXIMUM_ROW = 50;

    /**
     * @param  string  $actorId  who changes them, recorded with each change
     */
    public function __construct(
        private string $package,
        private SettingsTable $table,
        private SecretBox $secrets,
        private string $actorId,
    ) {}

    public function get(string $name): mixed
    {
        $row = $this->row($name);

        return $this->table->read([$row])[$row] ?? null;
    }

    public function set(string $name, mixed $value): void
    {
        $value === null ? $this->table->delete($this->row($name)) : $this->table->write($this->row($name), $value, $this->actorId);
    }

    public function secret(string $name): ?string
    {
        $row = $this->row($name, secret: true);
        $stored = $this->table->read([$row])[$row] ?? null;

        return is_string($stored) ? $this->secrets->decrypt($stored, 'settings/' . $row) : null;
    }

    public function setSecret(string $name, ?string $value): void
    {
        $row = $this->row($name, secret: true);
        $value === null ? $this->table->delete($row) : $this->table->write($row, $this->secrets->encrypt($value, 'settings/' . $row), $this->actorId);
    }

    /**
     * @throws LogicException for a name that is not one, or too long to keep
     */
    private function row(string $name, bool $secret = false): string
    {
        $row = 'ext/' . $this->package . '/' . ($secret ? 'secret/' : '') . $name;

        if (preg_match(self::NAME, $name) !== 1 || strlen($row) > self::MAXIMUM_ROW) {
            throw new LogicException(sprintf('Setting "%s" of package "%s" is not a name, or is too long to keep.', $name, $this->package));
        }

        return $row;
    }
}
