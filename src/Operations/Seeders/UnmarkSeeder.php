<?php

declare(strict_types=1);

namespace Croon\Operations\Seeders;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\ResourceNotFound;
use Croon\Operations\Shape;

/**
 * Takes the initial data mark off a record (`recordId`): its seeder is
 * removed, with the asset files no other seeder uses. Installations that
 * already ran it keep the record they created. It works by the seeder's
 * ID even when this installation does not have the record (a seeder that
 * came with the files and has not run here): the file goes all the same.
 */
final readonly class UnmarkSeeder extends SeederOperation
{
    public function name(): string
    {
        return 'seeders.unmark';
    }

    public function describe(): Description
    {
        return new Description(
            'Takes the initial data mark off a record and removes its seeder; installations that already ran it keep the record.',
            Shape::object([
                'recordId' => Shape::uuid('ID of the record.'),
            ]),
        );
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SeederInput);
        $record = $this->find($input, $context);

        if ($record === null && ! $this->seeders->isMarked($input->recordId)) {
            throw new ResourceNotFound(sprintf('Record "%s" does not exist.', $input->recordId));
        }

        $this->seeders->unmark($input->recordId);

        return ['recordId' => $input->recordId, 'initialData' => false];
    }
}
