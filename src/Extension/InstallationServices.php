<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Auth\WindowThrottle;
use Croon\Container;
use Croon\Database\Connection;
use Croon\Database\SettingsTable;
use Croon\Mail\InstallationMail;
use Croon\Schema\Schema;
use Croon\Support\SecretBox;
use DateTimeImmutable;
use LogicException;
use RuntimeException;

/**
 * The services an installation gives packages, built on first use from
 * its container: the same for operations (`OperationContext::services()`)
 * and public endpoints. Settings record `$actorId` as who changed them:
 * the person or token of an operation, the system actor at an endpoint.
 */
final readonly class InstallationServices implements PublicServices
{
    public function __construct(
        private Container $container,
        private string $actorId,
    ) {}

    public function settings(string $package): ExtensionSettings
    {
        return new StoredSettings(
            self::package($package),
            new SettingsTable($this->container->connection(), $this->container->clock),
            new SecretBox($this->container->config()->secret, 'settings'),
            $this->actorId,
        );
    }

    public function files(string $package): PrivateFiles
    {
        return new PrivateFileStore($this->container->paths->storage('private/' . self::package($package)), $this->container->connection());
    }

    public function signer(): Signer
    {
        return new SecretSigner($this->container->config()->secret, $this->container->clock);
    }

    public function mail(): ExtensionMail
    {
        return new InstallationMail($this->container->mailSettings(), $this->container->mailer, $this->container->settings());
    }

    public function panelUrl(string $path = ''): ?string
    {
        return $this->installationUrl('admin/' . ltrim($path, '/'));
    }

    public function installationUrl(string $path = ''): ?string
    {
        $address = $this->container->mailSettings()->get()->panelUrl;

        return $address === null ? null : $address . '/' . ltrim($path, '/');
    }

    public function now(): DateTimeImmutable
    {
        return $this->container->clock->now();
    }

    public function imageCopy(string $assetId, int $longestSide): ?ImageCopy
    {
        $asset = $this->container->assets()->find($assetId);

        if ($asset === null) {
            return null;
        }

        $path = tempnam($this->container->paths->storage(), 'image-copy-');

        if ($path === false) {
            throw new RuntimeException('Cannot create a file for the image copy.');
        }

        try {
            $copy = $this->container->derivedImages()->reducedCopy($asset, $longestSide, $path);
            $bytes = $copy === null ? false : file_get_contents($path);

            return $copy === null || $bytes === false ? null : new ImageCopy($copy['mime'], $bytes, $copy['width'], $copy['height']);
        } catch (RuntimeException) {
            // A file the image library cannot decode, or that is no longer there, has no copy.
            return null;
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function people(): People
    {
        return new InstallationPeople($this->container->userAdministration(), $this->container->roleAdministration(), $this->container->liveSchema(), $this->container->signInLimit());
    }

    public function connection(): Connection
    {
        return $this->container->connection();
    }

    public function schema(): Schema
    {
        return $this->container->liveSchema()->load();
    }

    public function records(): PublicRecords
    {
        return $this->container->submissions();
    }

    public function throttle(): PublicThrottle
    {
        return new WindowThrottle($this->container->connection(), $this->container->clock);
    }

    public function http(): PublicHttp
    {
        return $this->container->publicHttp();
    }

    /**
     * @throws LogicException for a name no package has
     */
    private static function package(string $name): string
    {
        return preg_match(ScopedRegistry::NAME, $name) === 1 ? $name : throw new LogicException(sprintf('"%s" is not the name of a package.', $name));
    }
}
