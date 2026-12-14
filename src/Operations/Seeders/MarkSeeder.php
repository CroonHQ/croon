<?php

declare(strict_types=1);

namespace Croon\Operations\Seeders;

use Croon\Operations\Description;
use Croon\Operations\OperationContext;
use Croon\Operations\OperationDenied;
use Croon\Operations\Shape;

/**
 * Marks a record (`recordId`) as initial data: its seeder is written to
 * `schema/seeders/`, travels with the schema files, and creates the record
 * on every other installation that does not have it yet. Marking a record
 * already marked writes its seeder again.
 */
final readonly class MarkSeeder extends SeederOperation
{
    public function name(): string
    {
        return 'seeders.mark';
    }

    public function describe(): Description
    {
        return new Description(
            'Marks a record as initial data: its seeder is written to the schema files and creates the record on every other installation that lacks it. Marking again rewrites the seeder.',
            Shape::object([
                'recordId' => Shape::uuid('ID of the record.'),
            ]),
        );
    }

    public function execute(object $input, OperationContext $context): array
    {
        assert($input instanceof SeederInput);
        [$record, $model] = $this->load($input, $context);

        // A visitor's submission is never initial data of another installation.
        if ($model->kind->holdsSubmissions()) {
            throw new OperationDenied('form_records');
        }

        $this->seeders->mark($record, $model);

        return ['recordId' => $record->id, 'initialData' => true];
    }
}
