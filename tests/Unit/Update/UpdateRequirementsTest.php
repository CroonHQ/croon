<?php

declare(strict_types=1);

use Croon\Install\Requirement;
use Croon\Tests\Support\FakeRelease;
use Croon\Tests\Support\TemporaryInstallation;
use Croon\Update\UpdateRequirements;
use Croon\Update\UpdateStore;

/**
 * @param  list<Requirement>  $requirements
 * @return array<string, bool>
 */
function passedById(array $requirements): array
{
    return array_column(array_map(static fn(Requirement $requirement): array => $requirement->toArray(), $requirements), 'passed', 'id');
}

it('checks what a release needs from this server', function (): void {
    $paths = TemporaryInstallation::create();
    $release = FakeRelease::build($paths->storage('release'), '9.0.0', ['index.php' => 'x'], php: '8.4.0');
    $store = new UpdateStore($paths->storage('update'));

    $old = new UpdateRequirements($paths->root, $store, '8.3.5', ['sodium', 'zip']);
    $current = new UpdateRequirements($paths->root, $store, '8.4.1', ['dom', 'sodium', 'zip']);

    expect(passedById($old->forRelease($release->manifest)))->toMatchArray(['php' => false, 'extensions' => false, 'sodium' => true, 'zip' => true, 'writable' => true])
        ->and(passedById($current->forRelease($release->manifest)))->toMatchArray(['php' => true, 'extensions' => true, 'disk_space' => true])
        ->and($old->forRelease($release->manifest)[1]->value)->toBe('dom');
});

it('needs sodium and zip to update at all', function (): void {
    $paths = TemporaryInstallation::create();
    $requirements = new UpdateRequirements($paths->root, new UpdateStore($paths->storage('update')), PHP_VERSION, ['dom']);

    expect(passedById($requirements->forUpdating()))->toBe(['sodium' => false, 'zip' => false, 'writable' => true]);
});
