<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Database\Connection;
use Croon\Schema\Schema;
use DateTimeImmutable;

/**
 * What the installation offers a package's code, both its operations
 * (`OperationContext::services()`) and its public endpoints (through
 * `PublicServices`, which adds what only those need). Each service is
 * Croon's own interface, so a package never handles the mail transport
 * or the installation's secret, and its tests answer from memory. A
 * package may use its own tables through `connection()`; it reaches the
 * core's data only through operations and these services. Part of the extension contract (see https://croon.dev/docs/extensions).
 */
interface ExtensionServices
{
    /**
     * The settings of `$package` (`pro`, or an extension's name). Package
     * code is trusted and runs in-process, so nothing stops it naming
     * another package; by convention it names only its own.
     */
    public function settings(string $package): ExtensionSettings;

    /**
     * The private files of `$package`, which the web server never serves.
     */
    public function files(string $package): PrivateFiles;

    /**
     * Signs and verifies texts with the installation's secret, such as a
     * short-lived link to a private file.
     */
    public function signer(): Signer;

    /**
     * Email through the installation's mail settings.
     */
    public function mail(): ExtensionMail;

    /**
     * The absolute address of the panel, or of `$path` in it (`forms/abc`),
     * built only from the installation's trusted address (Settings ›
     * Email), never from the address a request came in by; null when the
     * installation has none.
     */
    public function panelUrl(string $path = ''): ?string;

    /**
     * The absolute address of the installation, or of `$path` in it (a
     * media library file's `media/…`, as operations give it), built from
     * the same trusted address as `panelUrl()`; null when the installation
     * has none.
     */
    public function installationUrl(string $path = ''): ?string;

    public function now(): DateTimeImmutable;

    /**
     * A reduced copy of the image of the media library with ID `$assetId`,
     * scaled to fit `$longestSide` pixels (never enlarged) and encoded
     * anew, never the original file; null when there is no such asset,
     * it is not an image, or the server cannot process it (an SVG, a file
     * its image library cannot decode, or a server without one). It checks nobody's access: the
     * operation that asks checks its actor's, as Pro's alt text asks for
     * the media permission.
     *
     * @param  int<1, 4096>  $longestSide
     */
    public function imageCopy(string $assetId, int $longestSide): ?ImageCopy;

    /**
     * The schema Croon runs on (the applied one, never changes pending in
     * the files), such as to check that a model is a form and which of its
     * fields hold an email address.
     */
    public function schema(): Schema;

    /**
     * People and custom roles, for Croon Pro's team operations.
     */
    public function people(): People;

    /**
     * The installation's database, for the package's own tables, those its
     * migrations (`Registry::addMigration()`) create and name with its
     * prefix (`pro_`). The core's tables are not part of the contract:
     * read and change them only through operations and these services.
     */
    public function connection(): Connection;
}
