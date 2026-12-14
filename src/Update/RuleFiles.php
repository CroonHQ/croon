<?php

declare(strict_types=1);

namespace Croon\Update;

/**
 * The web server rule files a release ships inside folders that belong to
 * the installation, with the SHA-256 of every version of each that Croon
 * ever shipped, oldest first.
 *
 * An update writes such a file only when it is missing or still holds a
 * version Croon shipped, so rules a release adds (such as keeping scripts
 * in the media library from running) reach existing installations, while
 * a file the site's owner edited is kept and reported. Line endings are
 * ignored, since FTP clients may convert them. Changing one of these files
 * means adding its new hash here; a test checks the current files' hashes.
 */
final readonly class RuleFiles
{
    /** @var array<string, list<string>> hashes of every shipped version, by path */
    public const array SHIPPED = [
        'media/.htaccess' => [
            '2605dd0fe9d63d88bc3cfe7d789cb8ddcbb112997b2818cea909f1c63200ecc4',
            '9e705cc105b271bd6f7d8cfd56e97035b3a7965b44a1f2bb1f31a27e3bb7cafa',
            'c061f2c7e0c447f0e1be689930ed594367ff9641cbde400194853b28af063842',
            'f8d3579339a9bd91ac80b6f6b0cf0ade3e50735081d66231f012e31c310ae780',
        ],
        'storage/.htaccess' => [
            '0a0937e859da11578e77ca222bc2acd55bb41d339fcb725308d6d8ea8c53ad02',
        ],
    ];

    public static function isRuleFile(string $path): bool
    {
        return isset(self::SHIPPED[$path]);
    }

    /**
     * Whether the installation's `$file`, the rule file at `$path`, holds
     * a version Croon shipped.
     */
    public static function isShipped(string $path, string $file): bool
    {
        $contents = is_file($file) ? @file_get_contents($file) : false;

        return $contents !== false && in_array(self::hash($contents), self::SHIPPED[$path] ?? [], true);
    }

    /**
     * The SHA-256 of `$contents` with Windows line endings read as Unix ones.
     */
    public static function hash(string $contents): string
    {
        return hash('sha256', str_replace("\r\n", "\n", $contents));
    }
}
