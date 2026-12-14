<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

use Croon\Backups\Backup;
use Croon\Backups\BackupFailed;
use Croon\Backups\BackupManifest;
use Croon\Backups\BackupStore;
use Croon\Backups\ZipReader;
use Croon\Media\ChunkedUploads;
use Croon\Media\Upload;
use Croon\Operations\Description;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Support\Uuid;
use Croon\Validation\Input;
use Croon\Validation\ValidationFailed;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Adds a backup uploaded in chunks (`upload`, started with
 * `purpose: "backup"`; another is `not_found`) to the backups here, to
 * restore it: one downloaded before, or from another server. It must read
 * as a backup (`backup_invalid` otherwise, also when it was unzipped and
 * zipped again; `backup_newer` in a newer format), and is listed as made
 * when it was, under a name of its own. `backups.verify` checks its files.
 */
final readonly class UploadBackup extends BackupOperation implements ForPeople
{
    public function __construct(
        private ChunkedUploads $uploads,
        private BackupStore $store,
        private string $installationId,
    ) {}

    public function name(): string
    {
        return 'backups.upload';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Adds a backup uploaded in chunks (started with `purpose: "backup"`) to the backups here and returns the `backup`. It is refused if it does not read as one (`backup_invalid`) or is in a newer format (`backup_newer`).',
            Shape::object([
                'upload' => Shape::string('ID of the finished chunked upload of the backup.'),
            ]),
        );
    }

    public function parse(array $input): UploadBackupInput
    {
        $reader = new Input($input);
        $upload = $reader->matching('upload', '/^' . Upload::ID_PATTERN . '$/D');
        $reader->validate();

        return new UploadBackupInput($upload);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof UploadBackupInput);
        $upload = $this->uploads->find($input->upload, $context->personId());

        if ($upload === null || $upload->purpose !== Upload::BACKUP || ! $upload->isComplete()) {
            throw new ValidationFailed(['upload' => $upload === null || $upload->purpose !== Upload::BACKUP ? 'not_found' : 'incomplete']);
        }

        $path = $this->uploads->path($upload);

        try {
            [$manifest, $madeAt] = self::read($path);
        } catch (BackupFailed $exception) {
            $this->uploads->remove($upload);

            throw new OperationConflict($exception->reason === 'backup_newer' ? 'backup_newer' : 'backup_invalid');
        }

        $uploadedAt = $context->now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $backup = Backup::uploaded(BackupStore::nameFor($madeAt), Uuid::v7(), $manifest, (int) filesize($path), $uploadedAt, $this->installationId);

        try {
            $this->store->publish($path, $backup);
        } catch (BackupFailed $exception) {
            throw new OperationConflict($exception->reason);
        }

        $this->uploads->remove($upload);

        return ['backup' => $backup->toArray()];
    }

    /**
     * @return array{BackupManifest, DateTimeImmutable} its manifest, and when it was made
     *
     * @throws BackupFailed
     */
    private static function read(string $path): array
    {
        $reader = ZipReader::open($path);

        try {
            $entry = $reader->entries()[BackupManifest::FILE] ?? throw new BackupFailed('unreadable', 'The archive has no manifest.');
            $manifest = BackupManifest::parse($reader->contents($entry));

            if (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $manifest->createdAt) !== 1) {
                throw new BackupFailed('unreadable', 'The manifest does not say when the backup was made.');
            }

            return [$manifest, new DateTimeImmutable($manifest->createdAt)];
        } catch (BackupFailed $exception) {
            throw $exception;
        } catch (Exception $exception) {
            throw new BackupFailed('unreadable', 'The manifest does not say when the backup was made.', $exception);
        } finally {
            $reader->close();
        }
    }
}
