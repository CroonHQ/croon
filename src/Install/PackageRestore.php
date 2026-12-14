<?php

declare(strict_types=1);

namespace Croon\Install;

use Croon\Auth\Actor;
use Croon\Backups\BackupBuilder;
use Croon\Container;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\Job;
use Croon\Jobs\JobState;
use Croon\Operations\OperationConflict;
use Croon\Operations\ResourceNotFound;
use Croon\Packages\PackageImport;
use Croon\Users\Role;
use Croon\Users\User;
use Croon\Validation\ValidationFailed;
use SensitiveParameter;

/**
 * Restores a complete package into an installation being installed from
 * it, batch by batch from the installer page, on the settings that
 * `PendingInstallation` keeps until the end. The work is a `PackageImport`
 * restore: the package's checksums are verified, the restore is confirmed
 * (people and secrets with the package's password, or left out without
 * it), then the schema is applied as the starting schema and the project
 * settings, folders, assets, and records follow. When the job is done,
 * config.php is written, which marks the installation as installed.
 *
 * Until then the installer refuses to install again (`RestorePending`),
 * and the panel, the admin API, and the Content API keep answering as
 * before an installation, since there is no config.php. Only the
 * administrator the installer created goes on (`administrator()`), through
 * the panel session the installer opened for them or one they sign in for
 * again here, so a stranger who reaches `/install` meanwhile can neither
 * take the installation over nor drive it. A restore that failed for good
 * (a damaged package) can be replaced by one from another package, or the
 * installation finished without one.
 *
 * Every step holds `InstallLock`, so two never run at once.
 *
 * Mutable by design: it keeps the services of the installation being
 * restored once built, so a request opens its database once.
 */
final class PackageRestore
{
    private readonly PendingInstallation $pending;

    private readonly InstallPackages $packages;

    private ?Container $services = null;

    public function __construct(private readonly Container $container)
    {
        $this->pending = new PendingInstallation($container->paths);
        $this->packages = new InstallPackages($container->paths->storage('packages'), $container->paths->root);
    }

    public function isPending(): bool
    {
        return $this->pending->exists();
    }

    /**
     * The services of the installation being restored, on its pending settings.
     *
     * @throws OperationConflict `not_restoring` when no restore is under way
     */
    public function services(): Container
    {
        if (! $this->pending->exists()) {
            throw new OperationConflict('not_restoring');
        }

        return $this->services ??= $this->container->restoring($this->pending->read());
    }

    /**
     * The person a session belongs to, when they may go on with the
     * restore: the administrator who started it.
     *
     * @throws OperationConflict `not_restoring`
     */
    public function administrator(#[SensitiveParameter] string $session): ?User
    {
        $services = $this->services();
        $user = $services->sessions()->resolve($session);

        return $user !== null && $this->mayRestore($services, $user) ? $user : null;
    }

    /**
     * Opens a panel session for the administrator with these credentials,
     * when they may go on with the restore, and returns its secret.
     *
     * @throws OperationConflict `not_restoring`
     */
    public function signIn(string $email, #[SensitiveParameter] string $password): ?string
    {
        $services = $this->services();
        $user = $services->users()->findByCredentials($email, $password);

        if ($user === null || ! $this->mayRestore($services, $user)) {
            return null;
        }

        $services->users()->recordSignIn($user->id);

        return $services->sessions()->start($user);
    }

    /**
     * The latest restore, or null before one started.
     *
     * @throws OperationConflict `not_restoring`
     */
    public function job(): ?Job
    {
        return self::latest($this->services());
    }

    /**
     * Starts restoring package `$file`: the first one, or another after a
     * restore that failed for good. It is checked first, with its password.
     *
     * @throws OperationConflict `not_restoring`, `restore_running` while a restore has not ended, `write_failed`
     * @throws ValidationFailed as `InstallPackages::check()`
     * @throws InstallationInProgress
     */
    public function start(string $file, #[SensitiveParameter] ?string $password, Actor $actor): Job
    {
        $lock = InstallLock::acquire($this->container->paths);

        try {
            $services = $this->services();

            if (self::latest($services)?->state->isActive() === true) {
                throw new OperationConflict('restore_running');
            }

            $manifest = $this->packages->check($file, $password);
            $stored = $this->packages->adopt($file, $manifest, $services->clock->now());

            try {
                return $services->connection()->transaction(static fn(): Job => $services->packageImport()->startRestore($stored, $actor->id));
            } catch (ResourceNotFound) {
                throw new ValidationFailed(['package' => 'not_found']);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Runs one batch of the restore and, once it is done, completes the
     * installation.
     *
     * @throws OperationConflict `not_restoring`, `no_restore`
     * @throws InstallationInProgress
     */
    public function run(): Job
    {
        $lock = InstallLock::acquire($this->container->paths);

        try {
            $services = $this->services();
            $job = $services->connection()->transaction(static function () use ($services): Job {
                $job = self::locked($services);

                return $job->state->runs()
                    ? $services->jobs()->save($services->packageImport()->run($job, new BatchLimits(seconds: BackupBuilder::BATCH_SECONDS)))
                    : $job;
            });

            if ($job->state === JobState::Done) {
                $this->complete();
            }

            return $job;
        } finally {
            $lock->release();
        }
    }

    /**
     * Confirms a verified restore, with the password of its sealed people
     * and secrets, or none to leave them out.
     *
     * @throws OperationConflict `not_restoring`, `no_restore`, `not_checked`, `package_password`, `encryption_unavailable`
     * @throws InstallationInProgress
     */
    public function confirm(#[SensitiveParameter] ?string $password, Actor $actor): Job
    {
        $lock = InstallLock::acquire($this->container->paths);

        try {
            $services = $this->services();

            return $services->connection()->transaction(static fn(): Job => $services->jobs()->save($services->packageImport()->confirmRestore(self::locked($services), $password, $actor)));
        } finally {
            $lock->release();
        }
    }

    /**
     * Cancels a restore waiting for its confirmation, or one whose last
     * batch could not go on, so another package can be chosen or the
     * installation finished without one. What it wrote stays.
     *
     * @throws OperationConflict `not_restoring`, `no_restore`, `not_cancellable` while a batch may still run
     * @throws InstallationInProgress
     */
    public function cancel(): Job
    {
        $lock = InstallLock::acquire($this->container->paths);

        try {
            $services = $this->services();

            return $services->connection()->transaction(static function () use ($services): Job {
                $job = self::locked($services);

                if ($job->state !== JobState::Checked && ! ($job->state === JobState::Converting && $job->error !== null)) {
                    throw new OperationConflict('not_cancellable');
                }

                $cancelled = $services->jobs()->save($job->withState(JobState::Cancelled));
                $services->packageStore()->removeWork($job->id);

                return $cancelled;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Ends the installation without the package, after a restore that
     * failed for good, or before one started: what was restored stays.
     *
     * @throws OperationConflict `not_restoring`, `restore_running` while a restore has not ended
     * @throws InstallationInProgress
     */
    public function finish(): void
    {
        $lock = InstallLock::acquire($this->container->paths);

        try {
            if (self::latest($this->services())?->state->isActive() === true) {
                throw new OperationConflict('restore_running');
            }

            $this->complete();
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether `$user` may go on with the restore: the administrator who
     * started it, or, before any started, the installation's administrator.
     */
    private function mayRestore(Container $services, User $user): bool
    {
        $job = self::latest($services);

        return $user->role === Role::Admin->value && ($job === null || $job->createdBy === $user->id);
    }

    private static function latest(Container $services): ?Job
    {
        return $services->jobs()->latest(1, PackageImport::SUBJECT, [PackageImport::KIND])[0] ?? null;
    }

    /**
     * The latest restore, locked for this transaction.
     *
     * @throws OperationConflict `no_restore`
     */
    private static function locked(Container $services): Job
    {
        $latest = self::latest($services) ?? throw new OperationConflict('no_restore');

        return $services->jobs()->lock($latest->id) ?? throw new OperationConflict('no_restore');
    }

    /**
     * Writes config.php, which marks the installation as installed, and
     * removes what the installer checked the server with and the install
     * code, which has done its job.
     */
    private function complete(): void
    {
        $this->pending->complete();
        $this->services = null;
        (new ExposureProbe($this->container->paths))->remove();
        $this->packages->forgetAttempts();
    }
}
