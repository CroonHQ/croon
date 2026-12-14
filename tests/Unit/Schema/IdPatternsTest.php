<?php

declare(strict_types=1);

use Croon\Backups\BackupStore;
use Croon\Schema\ApiName;
use Croon\Schema\FieldTypes\SlugType;
use Croon\Schema\Ids;
use Croon\Schema\Locales;
use Croon\Users\Roles;

/**
 * `$` alone also matches before a final newline, so an ID ending in one
 * would pass: every anchored pattern takes the `D` modifier.
 */
it('refuses an identifier followed by a newline', function (string $pattern, string $valid): void {
    expect(preg_match($pattern, $valid))->toBe(1)
        ->and(preg_match($pattern, $valid . "\n"))->toBe(0);
})->with([
    'model' => [Ids::MODEL_PATTERN, 'm_news00000000'],
    'field' => [Ids::FIELD_PATTERN, 'f_title0000000'],
    'section' => [Ids::SECTION_PATTERN, 's_group0000000'],
    'menu entry' => [Ids::NAVIGATION_PATTERN, 'n_blog00000000'],
    'role' => [Roles::idPattern(), '6f1c2c3a-1111-4222-8333-444455556666'],
    'API name' => [ApiName::PATTERN, 'news'],
    'language' => [Locales::PATTERN, 'pt-BR'],
    'slug' => [SlugType::PATTERN, 'hello-world'],
]);

it('refuses a backup name followed by a newline', function (): void {
    expect(BackupStore::isName('backup-20261117-010203-a1b2c3.zip'))->toBeTrue()
        ->and(BackupStore::isName("backup-20261117-010203-a1b2c3.zip\n"))->toBeFalse();
});
