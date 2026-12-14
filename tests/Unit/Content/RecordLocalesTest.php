<?php

declare(strict_types=1);

use Croon\Content\RecordLocales;
use Croon\Schema\Locale;
use Croon\Schema\Schema;

function recordLocalesSchema(): Schema
{
    return new Schema([], [new Locale('ca', 'Català'), new Locale('en', 'English'), new Locale('es', 'Español')]);
}

it('reads record languages in project order, without languages the project lost', function (): void {
    $schema = recordLocalesSchema();

    expect(RecordLocales::resolve(null, $schema))->toBeNull()
        ->and(RecordLocales::resolve(['es', 'fr', 'ca'], $schema))->toBe(['ca', 'es'])
        // A list left without languages follows every language again.
        ->and(RecordLocales::resolve(['fr'], $schema))->toBeNull()
        ->and(RecordLocales::codes(['fr'], $schema))->toBe(['ca', 'en', 'es'])
        ->and(RecordLocales::codes(['en'], $schema))->toBe(['en']);
});

it('tells whether a record is in a language and where its values fall back', function (): void {
    $schema = recordLocalesSchema();

    expect(RecordLocales::includes(null, 'fr', $schema))->toBeTrue()
        ->and(RecordLocales::includes(['en'], 'ca', $schema))->toBeFalse()
        ->and(RecordLocales::includes(['fr'], 'ca', $schema))->toBeTrue()
        ->and(RecordLocales::fallback(null, $schema))->toBe('ca')
        ->and(RecordLocales::fallback(['ca', 'en'], $schema))->toBe('ca')
        ->and(RecordLocales::fallback(['en', 'es'], $schema))->toBeNull();
});
