<?php

declare(strict_types=1);

use Croon\Extension\Extension;
use Croon\Extension\ExtensionServices;
use Croon\Extension\Housekeeping;
use Croon\Extension\Registry;
use Croon\Tests\Support\TemporaryInstallation;

/**
 * Housekeeping that notes each time it runs, and the time the services
 * gave it.
 */
final class NotedHousekeeping implements Housekeeping
{
    /** @var list<string> */
    public array $runs = [];

    public function tidy(ExtensionServices $services): void
    {
        $this->runs[] = $services->now()->format(DATE_ATOM);
    }
}

it('runs packages’ housekeeping each time the scheduler checks, past one that fails', function (): void {
    $noted = new NotedHousekeeping();
    testPackages([new readonly class ($noted) implements Extension {
        public function __construct(private Housekeeping $noted) {}

        public function register(Registry $registry): void
        {
            $registry->addHousekeeping(new class implements Housekeeping {
                public function tidy(ExtensionServices $services): void
                {
                    throw new RuntimeException('Broken on purpose.');
                }
            });
            $registry->addHousekeeping($this->noted);
        }
    }]);
    $paths = TemporaryInstallation::create(installed: true);
    $trigger = testContainer($paths)->scheduleTrigger();
    $log = ini_set('error_log', $paths->storage('errors.log'));

    try {
        expect($trigger->whenDue())->not->toBeNull()
            ->and($trigger->whenDue())->toBeNull()
            ->and($trigger->now())->not->toBeNull()
            ->and($noted->runs)->toHaveCount(2)
            ->and((string) file_get_contents($paths->storage('errors.log')))->toContain('Broken on purpose.');
    } finally {
        ini_set('error_log', is_string($log) ? $log : '');
    }
});

it('removes the work files packages left a day ago, and keeps newer ones', function (): void {
    $paths = TemporaryInstallation::create(installed: true);
    $container = testContainer($paths);
    $files = $container->extensionServices()->files('test');
    [$old, $new] = [$files->workPath(), $files->workPath()];
    file_put_contents($old, 'left behind');
    file_put_contents($new, 'being written');
    touch($old, time() - 2 * 86400);

    $container->housekeeping();

    expect(dirname($old))->toBe($paths->storage('private/test/work'))
        ->and(file_exists($old))->toBeFalse()
        ->and(file_exists($new))->toBeTrue();
});
