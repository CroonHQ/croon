<?php

declare(strict_types=1);

namespace Croon\Extension;

/**
 * A package's own settings, by name: JSON values, and secrets (such as an
 * API key) kept encrypted with the installation's secret. They live in the
 * database, travel in backups, and never in export packages. Part of the
 * extension contract (see https://croon.dev/docs/extensions).
 */
interface ExtensionSettings
{
    /**
     * The value of `$name`, or null when it was never set.
     */
    public function get(string $name): mixed;

    /**
     * Stores `$value`, anything JSON can hold; null removes it.
     */
    public function set(string $name, mixed $value): void;

    /**
     * The secret `$name`, decrypted, or null when none is set or it cannot
     * be read (encrypted by another installation, from a restored backup).
     */
    public function secret(string $name): ?string;

    /**
     * Stores the secret `$name`, encrypted; null removes it.
     */
    public function setSecret(string $name, ?string $value): void;
}
