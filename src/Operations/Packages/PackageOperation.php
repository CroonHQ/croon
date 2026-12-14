<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Auth\Actor;
use Croon\Auth\Permission;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Operations\Operation;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Packages\Package;
use Croon\Packages\PackageBuilder;
use Croon\Packages\PackageImport;
use Croon\Packages\PackageStore;
use Croon\Packages\PackageType;
use Croon\Validation\Input;

/**
 * Base of the package operations. They need the schema permission, and
 * each then checks the package's type against the actor
 * (`PackageType::handledBy()`): a complete package, which holds people and
 * secrets, answers as missing to anyone without the project permission,
 * and another type they may not handle is refused (`forbidden`).
 */
abstract readonly class PackageOperation implements Operation
{
    public function permission(): Permission
    {
        return Permission::ManageSchema;
    }

    /**
     * Refuses `$actor` a package of `$type` they may not handle.
     *
     * @throws ResourceNotFound for a complete package, to those who may not learn of one
     * @throws OperationDenied `forbidden` for another type they may not handle
     */
    protected static function authorize(PackageType $type, Actor $actor, string $missing): void
    {
        if (! $type->visibleTo($actor->access)) {
            throw new ResourceNotFound($missing);
        }

        if (! $type->handledBy($actor->access)) {
            throw new OperationDenied('forbidden');
        }
    }

    /**
     * Package `$file`, once `$actor` may handle it.
     *
     * @throws ResourceNotFound when there is none, or `$actor` may not learn of it
     * @throws OperationDenied `forbidden`
     */
    protected static function package(PackageStore $store, string $file, Actor $actor): Package
    {
        $missing = sprintf('Package "%s" does not exist.', $file);
        $package = $store->find($file) ?? throw new ResourceNotFound($missing);
        self::authorize($package->packageType(), $actor, $missing);

        return $package;
    }

    /**
     * The export or import job `$id`, once `$actor` may handle the package
     * it makes or imports; with `$lock`, locked until the operation's
     * transaction ends.
     *
     * @throws ResourceNotFound when there is none, the job is of another kind, or `$actor` may not learn of it
     * @throws OperationDenied `forbidden`
     */
    protected static function packageJob(JobRepository $jobs, PackageStore $store, string $id, Actor $actor, bool $lock = false): Job
    {
        $missing = sprintf('Package job "%s" does not exist.', $id);
        $job = $lock ? $jobs->lock($id) : $jobs->find($id);

        if ($job === null || ! in_array($job->kind, [PackageBuilder::KIND, PackageImport::KIND], true)) {
            throw new ResourceNotFound($missing);
        }

        self::authorize($store->typeOf($job), $actor, $missing);

        return $job;
    }

    /**
     * The `file` of `$input`, a package's name.
     *
     * @param  array<mixed>  $input
     */
    protected static function file(array $input): PackageFileInput
    {
        $reader = new Input($input);
        $file = $reader->matching('file', '/^' . PackageStore::FILE_PATTERN . '$/D');
        $reader->validate();

        return new PackageFileInput($file);
    }

    /**
     * The `id` of `$input`, a job's UUID.
     *
     * @param  array<mixed>  $input
     */
    protected static function jobId(array $input): PackageJobInput
    {
        $reader = new Input($input);
        $id = $reader->uuid('id');
        $reader->validate();

        return new PackageJobInput((string) $id);
    }
}
