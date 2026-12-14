<?php

declare(strict_types=1);

namespace Croon\Extension;

use Croon\Auth\LanguageScope;
use Croon\Database\Migrations\Migrations;
use Croon\Schema\Conversions\Converters;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\Validations\Validations;

/**
 * What Croon itself registers, first, through the same registry packages
 * use. Its operations are the exception: they need the installation's
 * services, so the container builds them (see `Container::catalog()`).
 */
final readonly class Core implements Extension
{
    public function register(Registry $registry): void
    {
        $types = FieldTypes::core();

        foreach (Validations::core()->all() as $validation) {
            $registry->addValidation($validation);
        }

        foreach ($types->all() as $type) {
            $registry->addFieldType($type);
        }

        foreach (Converters::core($types)->all() as $converter) {
            $registry->addConversion($converter);
        }

        foreach (Migrations::all() as $migration) {
            $registry->addMigration($migration);
        }

        $registry->addRecordWriteRule(new LanguageScope());
    }
}
