<?php

declare(strict_types=1);

namespace Croon\Http;

use Croon\Container;
use Croon\Example\ExampleInstaller;
use Croon\Http\Controller\AccountLinkController;
use Croon\Http\Controller\AdminOperationController;
use Croon\Http\Controller\BackupDownloadController;
use Croon\Http\Controller\ContentController;
use Croon\Http\Controller\DeployReportController;
use Croon\Http\Controller\HealthController;
use Croon\Http\Controller\InstallController;
use Croon\Http\Controller\InstallPackagesController;
use Croon\Http\Controller\InstallRestoreController;
use Croon\Http\Controller\InstallStatusController;
use Croon\Http\Controller\LoginController;
use Croon\Http\Controller\LogoutController;
use Croon\Http\Controller\McpController;
use Croon\Http\Controller\MediaController;
use Croon\Http\Controller\OAuthMetadataController;
use Croon\Http\Controller\OAuthRegisterController;
use Croon\Http\Controller\OAuthTokenController;
use Croon\Http\Controller\OpenApiController;
use Croon\Http\Controller\PackageDownloadController;
use Croon\Http\Controller\PasswordResetController;
use Croon\Http\Controller\ProjectController;
use Croon\Http\Controller\ProjectLogoController;
use Croon\Http\Controller\PublicEndpointController;
use Croon\Http\Controller\RecoveryController;
use Croon\Http\Controller\RootController;
use Croon\Http\Controller\SchedulerController;
use Croon\Http\Controller\ShellController;
use Croon\Http\Controller\SyncController;
use Croon\Http\Controller\UploadController;
use Croon\Install\ExposureProbe;
use Croon\Install\Installer;
use Croon\Install\InstallPackages;
use Croon\Install\InstallPasswordThrottle;
use Croon\Install\PackageRestore;
use Croon\Install\PendingInstallation;
use Croon\Install\ProjectFiles;
use Croon\Install\Requirements;
use LogicException;

/**
 * Builds the controller of a matched route with its dependencies.
 */
final readonly class ControllerResolver
{
    public function __construct(private Container $container) {}

    /**
     * @param  class-string<Controller>  $class
     * @param  array<mixed>  $route  the matched route's attributes
     */
    public function resolve(string $class, array $route = []): Controller
    {
        $paths = $this->container->paths;

        return match ($class) {
            ShellController::class => $this->shell($route[Routes::APP] ?? null),
            RootController::class => new RootController($this->container->installed()),
            OAuthMetadataController::class => new OAuthMetadataController($this->container->installed()),
            HealthController::class => new HealthController($this->container->maintenance()->isOn($this->container->clock->now())),
            InstallStatusController::class => new InstallStatusController(
                $this->container->installed(),
                new Requirements($paths),
                new ExposureProbe($paths),
                new InstallPackages($paths->storage('packages'), $paths->root),
                new PendingInstallation($paths),
                ExampleInstaller::unavailable($paths),
                new ProjectFiles($paths),
            ),
            InstallController::class => new InstallController(new Installer($this->container), new PackageRestore($this->container), new InstallPasswordThrottle($paths)),
            InstallPackagesController::class => new InstallPackagesController(
                $this->container->installed(),
                new InstallPackages($paths->storage('packages'), $paths->root),
                new InstallPasswordThrottle($paths),
            ),
            InstallRestoreController::class => new InstallRestoreController(
                $this->container->installed(),
                new PackageRestore($this->container),
                new InstallPackages($paths->storage('packages'), $paths->root),
                new InstallPasswordThrottle($paths),
            ),
            LoginController::class,
            LogoutController::class,
            PasswordResetController::class,
            RecoveryController::class,
            AccountLinkController::class,
            AdminOperationController::class,
            OpenApiController::class,
            McpController::class,
            OAuthRegisterController::class,
            OAuthTokenController::class,
            BackupDownloadController::class,
            PackageDownloadController::class,
            ContentController::class,
            SyncController::class,
            SchedulerController::class,
            DeployReportController::class,
            ProjectController::class,
            ProjectLogoController::class,
            UploadController::class,
            PublicEndpointController::class,
            MediaController::class => new $class($this->container),
            default => new $class(),
        };
    }

    /**
     * The panel code of the packages loaded, each with a hash of its
     * contents (`?v=`), so a browser fetches it again whenever the package
     * changes it. Hosts serve these files themselves, often cached for
     * weeks, and a file's time is no proof of change: an FTP client may
     * keep the time a file had on the computer it came from.
     *
     * @return list<string>
     */
    private function panelModules(): array
    {
        return array_map(function (string $path): string {
            $file = $this->container->paths->root . '/' . $path;
            $hash = is_file($file) ? hash_file('xxh3', $file) : false;

            return $hash === false ? $path : "{$path}?v={$hash}";
        }, $this->container->catalogs()->panelModules());
    }

    /**
     * The panel is available once installed; the installer only before.
     */
    private function shell(mixed $app): ShellController
    {
        $installed = $this->container->installed();
        $paths = $this->container->paths;

        return match ($app) {
            Routes::PANEL => new ShellController($paths->panel('index.html'), $installed, '/install/', $installed ? $this->panelModules() : []),
            Routes::INSTALLER => new ShellController($paths->panel('install.html'), ! $installed, '/admin/'),
            default => throw new LogicException('Shell route without a known app.'),
        };
    }
}
