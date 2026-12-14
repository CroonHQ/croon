<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

use Croon\Backups\BackupStore;
use Croon\Backups\BackupVerifier;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * Starts verifying a finished backup (`file`): `backups.run` then checks
 * its archive against its manifest, batch by batch. One a newer Croon made
 * in a format this one does not know is refused (`backup_newer`).
 */
final readonly class VerifyBackup extends BackupOperation
{
    public function __construct(private BackupVerifier $verifier) {}

    public function name(): string
    {
        return 'backups.verify';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts verifying a finished backup against its manifest and returns the `job`; `backups.run` then checks it batch by batch. Refuses with `backup_newer` one made in a newer format.',
            Shape::object([
                'file' => Shape::string('File name of the backup, as `backups.list` gives it.'),
            ]),
        );
    }

    public function parse(array $input): BackupFileInput
    {
        return new BackupFileInput(self::file($input));
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof BackupFileInput);

        return ['job' => $this->verifier->start($input->file, $context->actor->id)->toArray()];
    }

    /**
     * The `file` of `$input`, a backup's name.
     *
     * @param  array<mixed>  $input
     */
    public static function file(array $input): string
    {
        $reader = new Input($input);
        $file = $reader->matching('file', '/^' . BackupStore::FILE_PATTERN . '$/D');
        $reader->validate();

        return $file;
    }
}
