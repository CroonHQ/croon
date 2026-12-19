<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

use Croon\Backups\Restore\BackupRestorer;
use Croon\Mail\MailSettingsRepository;
use Croon\Operations\Description;
use Croon\Operations\Destructive;
use Croon\Operations\ForPeople;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;

/**
 * Starts restoring a finished backup (`file`), which replaces the
 * database, the schema, and the files of this installation with the
 * backup's: `backups.run` then does it, batch by batch, after backing up
 * the installation as it is. Only people do it: it replaces the accounts,
 * roles, and tokens too, and signs everyone out.
 */
final readonly class RestoreBackup extends BackupOperation implements Destructive, ForPeople
{
    public function __construct(private BackupRestorer $restorer, private MailSettingsRepository $mail) {}

    public function name(): string
    {
        return 'backups.restore';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts restoring a finished backup and returns the `job`; `backups.run` then does it batch by batch. It replaces the database, the schema, and the files of this installation with the backup\'s, after making a backup of them as they are, and signs everyone out.',
            Shape::object([
                'file' => Shape::string('File name of the backup, as `backups.list` gives it.'),
            ]),
        );
    }

    public function consequence(object $input, OperationContext $context): string
    {
        assert($input instanceof BackupFileInput);

        return sprintf('replace everything in this installation with the backup “%s”', $input->file);
    }

    public function parse(array $input): BackupFileInput
    {
        return new BackupFileInput(VerifyBackup::file($input));
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof BackupFileInput);
        // Reading the mail settings binds a password saved before passwords were
        // bound to its server, so the backup cannot bring it back beside another.
        $this->mail->get();

        return ['job' => $this->restorer->start($input->file, $context->personId())->toArray()];
    }
}
