<?php

declare(strict_types=1);

namespace Croon\Operations\Packages;

use Croon\Backups\BackupFailed;
use Croon\Media\ChunkedUploads;
use Croon\Media\Upload;
use Croon\Operations\Description;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Shape;
use Croon\Packages\Package;
use Croon\Packages\PackageReader;
use Croon\Packages\PackageRefused;
use Croon\Packages\PackageStore;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;
use DateTimeImmutable;

/**
 * Adds a package uploaded in chunks (`upload`, started with
 * `purpose: "package"`; another is `not_found`) to the packages here, to
 * inspect and import it: it must read as a package (`package_invalid`
 * otherwise, `package_newer` in a newer format), of a type the actor
 * handles (`forbidden` otherwise, and the upload is removed, so a complete
 * package never stays with someone who may not see it); its checksums are
 * checked by `packages.inspect`. It is listed as uploaded, under a name of
 * its own, and answers `package`.
 */
final readonly class UploadPackage extends PackageOperation
{
    public function __construct(
        private ChunkedUploads $uploads,
        private PackageStore $store,
    ) {}

    public function name(): string
    {
        return 'packages.upload';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Adds a package uploaded in chunks (started with `purpose: "package"`) to the packages here and returns the `package`. It is refused if it does not read as a package (`package_invalid`), is in a newer format (`package_newer`), or is of a type the actor may not handle (`forbidden`).',
            Shape::object([
                'upload' => Shape::string('ID of the finished chunked upload of the package.'),
            ]),
        );
    }

    public function parse(array $input): UploadPackageInput
    {
        $reader = new Input($input);
        $upload = $reader->matching('upload', '/^' . Upload::ID_PATTERN . '$/D');
        $reader->validate();

        return new UploadPackageInput($upload);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UploadPackageInput);
        $upload = $this->uploads->find($input->upload, $context->actor->id);

        // An upload for the media library is no package's: it was held to the media limit only.
        if ($upload === null || $upload->purpose !== Upload::PACKAGE || ! $upload->isComplete()) {
            throw new ValidationFailed(['upload' => $upload === null || $upload->purpose !== Upload::PACKAGE ? 'not_found' : 'incomplete']);
        }

        $path = $this->uploads->path($upload);

        try {
            $reader = PackageReader::open($path);
            $manifest = $reader->manifest;
            $reader->close();
        } catch (PackageRefused $exception) {
            $this->uploads->remove($upload);

            throw new OperationConflict($exception->reason);
        }

        if (! $manifest->type->handledBy($context->actor->access)) {
            $this->uploads->remove($upload);

            throw new OperationDenied('forbidden');
        }

        $package = Package::of(PackageStore::nameFor($context->now), $manifest, Package::UPLOADED, (int) filesize($path), new DateTimeImmutable());

        try {
            $this->store->publish($path, $package);
        } catch (BackupFailed $exception) {
            throw new OperationConflict($exception->reason);
        }

        $this->uploads->remove($upload);

        return ['package' => $package->toArray()];
    }
}
