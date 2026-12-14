<?php

declare(strict_types=1);

use Croon\Update\RuleFiles;

it('knows the hash of every rule file as this version ships it', function (string $path): void {
    $contents = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);

    expect(RuleFiles::SHIPPED[$path])->toContain(RuleFiles::hash($contents));
})->with(array_keys(RuleFiles::SHIPPED));

it('reads a shipped version with Windows line endings as shipped, and an edited one as not', function (): void {
    $folder = sys_get_temp_dir() . '/croon-rules-' . bin2hex(random_bytes(4));
    mkdir($folder);
    $shipped = (string) file_get_contents(dirname(__DIR__, 3) . '/media/.htaccess');
    file_put_contents($folder . '/converted', str_replace("\n", "\r\n", $shipped));
    file_put_contents($folder . '/edited', $shipped . "# mine\n");

    try {
        expect(RuleFiles::isShipped('media/.htaccess', $folder . '/converted'))->toBeTrue()
            ->and(RuleFiles::isShipped('media/.htaccess', $folder . '/edited'))->toBeFalse()
            ->and(RuleFiles::isShipped('media/.htaccess', $folder . '/missing'))->toBeFalse()
            ->and(RuleFiles::isShipped('schema/.htaccess', $folder . '/converted'))->toBeFalse();
    } finally {
        array_map(unlink(...), glob($folder . '/*') ?: []);
        rmdir($folder);
    }
});
