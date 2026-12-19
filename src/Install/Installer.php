<?php

declare(strict_types=1);

namespace Croon\Install;

use Croon\Config\Config;
use Croon\Config\ConfigFile;
use Croon\Container;
use Croon\Database\Connection;
use Croon\Database\Migrator;
use Croon\Database\SettingsTable;
use Croon\Example\ExampleInstaller;
use Croon\Mail\MailSettings;
use Croon\Mail\MailSettingsRepository;
use Croon\Paths;
use Croon\Support\SystemClock;
use Croon\Support\Uuid;
use Croon\Users\Role;
use Croon\Users\SignInLimit;
use Croon\Users\UserRepository;
use Croon\Validation\ValidationFailed;
use LogicException;
use PDOException;
use Throwable;

/**
 * Turns an uploaded copy of Croon into a working installation: database,
 * internal tables, first administrator, the panel's address (which links
 * in emails point to), and config.php, whose existence marks the
 * installation as done.
 *
 * Every step can be retried after a failure: migrations are recorded, and the
 * administrator and config.php are created in one transaction, so a failed
 * write of config.php leaves no administrator behind.
 *
 * Installing with the example project (`ExampleInstaller`) adds it in
 * that same transaction, on the same connection, so a failure leaves no
 * administrator and nothing of the example behind.
 *
 * Installing from a package checks the package and its password first (a
 * complete one this server reads, made with that password), and then
 * writes the settings to `PendingInstallation` instead of config.php: the
 * installation is done only once `PackageRestore` has restored it. While a
 * restore is under way the installer refuses to start another installation
 * (`RestorePending`).
 */
final readonly class Installer
{
    private PendingInstallation $pending;

    private InstallPackages $packages;

    private Paths $paths;

    public function __construct(private Container $container)
    {
        $this->paths = $container->paths;
        $this->pending = new PendingInstallation($this->paths);
        $this->packages = new InstallPackages($this->paths->storage('packages'), $this->paths->root);
    }

    public function isInstalled(): bool
    {
        return (new ConfigFile($this->paths->config()))->exists();
    }

    /**
     * @param  string  $panelUrl  the installation's address as the installer reached it (scheme, host, and base path)
     *
     * @throws AlreadyInstalled
     * @throws RestorePending while an installation from a package is being restored
     * @throws InstallationInProgress
     * @throws ValidationFailed also when the server does not meet the requirements, the package cannot be installed from, the example project cannot be added (`example: unavailable`), or `schema/` already holds a project while a package waits (`schema: project_and_package`)
     */
    public function install(InstallRequest $request, string $panelUrl): Config
    {
        $lock = InstallLock::acquire($this->paths);

        try {
            return $this->run($request, $panelUrl);
        } finally {
            $lock->release();
        }
    }

    private function run(InstallRequest $request, string $panelUrl): Config
    {
        $configFile = new ConfigFile($this->paths->config(), $this->paths->storage());

        if ($configFile->exists()) {
            throw new AlreadyInstalled('Croon is already installed.');
        }

        if ($this->pending->exists()) {
            throw new RestorePending('A package is being restored into this installation.');
        }

        if (! Requirements::allRequiredPassed((new Requirements($this->paths))->check())) {
            throw new ValidationFailed(['requirements' => 'not_met']);
        }

        // A package carries its own structure, and a project's files already there would be another.
        if ((new ProjectFiles($this->paths))->exists() && $this->packages->count() > 0) {
            throw new ValidationFailed(['schema' => 'project_and_package']);
        }

        if ($request->example && ExampleInstaller::unavailable($this->paths) !== null) {
            throw new ValidationFailed(['example' => 'unavailable']);
        }

        if ($request->package !== null) {
            $this->packages->check($request->package, $request->packagePassword);
        }

        try {
            $connection = Connection::open($request->database, $this->paths->root);
        } catch (PDOException) {
            throw new ValidationFailed(['database' => 'connection_failed']);
        }

        $users = new UserRepository($connection, passwords: $this->container->passwords);

        // Ownership is decided before any migration runs: an earlier
        // installation's tables must not be altered by a wrong choice. Our own
        // interrupted install has none, since the administrator is only
        // committed together with config.php.
        if ($this->prefixHasUsers($users)) {
            throw new ValidationFailed(['database.prefix' => 'already_used']);
        }

        (new Migrator($connection, $this->container->catalogs()->migrations()))->migrate();

        $config = new Config(
            installationId: Uuid::v7(),
            environment: $request->environment,
            schemaEditing: $request->schemaEditing,
            secret: bin2hex(random_bytes(32)),
            database: $request->database,
        );

        $example = $request->example ? $this->container->installing($config, $connection)->exampleInstaller() : null;

        try {
            $connection->transaction(function () use ($users, $request, $configFile, $config, $connection, $panelUrl, $example): void {
                $adminId = $users->create($request->adminName, $request->adminEmail, $request->adminPassword, Role::Admin->value);
                // Whoever installs is the one Croon Community lets in, whatever people a package brings.
                (new SettingsTable($connection, new SystemClock()))->write(SignInLimit::OWNER_SETTING, $adminId, $adminId);
                $address = MailSettings::panelAddress($panelUrl);

                // The address the admin is installing from is the one they reach the panel by.
                if ($address !== null) {
                    $mail = MailSettingsRepository::withSecret($connection, new SystemClock(), $config->secret, $this->paths->storage());
                    $mail->save(new MailSettings(), new MailSettings(panelUrl: $address), $adminId);
                }

                $example?->install($users->find($adminId) ?? throw new LogicException('The new administrator is missing.'));

                // Installing from a package ends when the package is restored.
                $request->package === null ? $configFile->write($config) : $this->pending->write($config);
            });
        } catch (Throwable $exception) {
            $example?->discard();
            $request->package === null ? $configFile->delete() : $this->pending->delete();

            throw $exception;
        }

        if ($request->package === null) {
            (new ExposureProbe($this->paths))->remove();
            $this->packages->forgetAttempts();
        }

        return $config;
    }

    private function prefixHasUsers(UserRepository $users): bool
    {
        try {
            return $users->count() > 0;
        } catch (PDOException) {
            return false;
        }
    }
}
