<?php

declare(strict_types=1);

namespace Croon;

/**
 * Locations inside a Croon installation, resolved from its root folder.
 */
final readonly class Paths
{
    public function __construct(public string $root) {}

    public function config(): string
    {
        return $this->root . '/config.php';
    }

    public function storage(string $file = ''): string
    {
        return rtrim($this->root . '/storage/' . $file, '/');
    }

    /**
     * The schema folder: structure as files, versioned with the site's
     * project, never served.
     */
    public function schema(string $file = ''): string
    {
        return rtrim($this->root . '/schema/' . $file, '/');
    }

    /**
     * The public media folder: the library's files, served by the web
     * server itself.
     */
    public function media(string $file = ''): string
    {
        return rtrim($this->root . '/media/' . $file, '/');
    }

    /**
     * The Pro package's folder, which updates of Croon never touch.
     */
    public function pro(string $file = ''): string
    {
        return rtrim($this->root . '/pro/' . $file, '/');
    }

    public function panel(string $file): string
    {
        return $this->root . '/assets/panel/' . $file;
    }
}
