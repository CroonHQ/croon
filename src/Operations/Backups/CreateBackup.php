<?php

declare(strict_types=1);

namespace Croon\Operations\Backups;

use Croon\Backups\BackupBuilder;
use Croon\Backups\BackupReason;
use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\Shape;
use Croon\Validation\Input;

/**
 * Starts a backup: the database, `schema/`, the project's logos and icon, and the
 * media library's originals when `media` is true, kept as made by hand
 * (`BackupReason::manual()`). It is made by `backups.run`, batch by batch;
 * one backup or verification runs at a time (`backup_running`).
 */
final readonly class CreateBackup extends BackupOperation
{
    public function __construct(private BackupBuilder $builder) {}

    public function name(): string
    {
        return 'backups.create';
    }

    public function changesData(): bool
    {
        return true;
    }

    public function describe(): Description
    {
        return new Description(
            'Starts a backup of the database, the schema, the project\'s logos and icon, and optionally the media library, and returns the `job`. `backups.run` makes it batch by batch, and only one backup or verification runs at a time (`backup_running`).',
            Shape::object([
                'media' => Shape::boolean('True to include the media library\'s originals. False by default.')->optional(),
            ]),
        );
    }

    public function parse(array $input): CreateBackupInput
    {
        $reader = new Input($input);
        $media = $reader->bool('media');
        $reader->validate();

        return new CreateBackupInput($media);
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof CreateBackupInput);

        return ['job' => $this->builder->start($input->media, BackupReason::manual(), $context->actor->id, $context->now)->toArray()];
    }
}
