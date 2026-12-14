<?php

declare(strict_types=1);

use Croon\Build\ThirdPartyNotices;
use Croon\Tests\Support\TemporaryInstallation;

/**
 * A panel build's list of modules over a `node_modules/` whose packages
 * hold `$files` (path under `node_modules/` => contents).
 *
 * @param  array<string, string>  $files
 * @param  list<string>  $modules  paths under `node_modules/`
 * @return string the list's file
 */
function noticesModules(array $files, array $modules): string
{
    $folder = TemporaryInstallation::create()->storage('notices');

    foreach ($files as $path => $contents) {
        $file = $folder . '/node_modules/' . $path;

        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }

        file_put_contents($file, $contents);
    }

    $list = $folder . '/modules.json';
    file_put_contents($list, json_encode(
        [...array_map(static fn(string $module): string => $folder . '/node_modules/' . $module, $modules), $folder . '/panel/src/main.ts'],
        JSON_THROW_ON_ERROR,
    ));

    return $list;
}

it('lists each compiled package once, by name, with its license files', function (): void {
    $list = noticesModules([
        'vue/package.json' => '{"name":"vue","version":"3.5.0","license":"MIT"}',
        'vue/LICENSE' => "The MIT License\n\nCopyright (c) Evan You\n",
        'vue/README.md' => 'Not a license.',
        '@tiptap/core/package.json' => '{"name":"@tiptap/core","version":"3.32.2","license":"MIT"}',
        '@tiptap/core/LICENSE.md' => 'MIT, Tiptap',
        'dompurify/package.json' => '{"name":"dompurify","version":"3.4.18","license":"(MPL-2.0 OR Apache-2.0)"}',
        'dompurify/LICENSE' => 'Dual licensed',
        'dompurify/NOTICE.txt' => 'A notice',
    ], ['vue/dist/vue.js', 'vue/dist/other.js', '@tiptap/core/dist/index.js', 'dompurify/dist/purify.js']);

    $notices = ThirdPartyNotices::fromBundledModules('Croon', $list);
    $markdown = $notices->toMarkdown();

    expect(array_map(static fn(array $entry): string => $entry['package']->name, $notices->entries))->toBe(['core', 'dompurify', 'vue'])
        ->and($notices->entries[1]['texts'])->toBe(['Dual licensed', 'A notice'])
        ->and($markdown)->toStartWith("# Third-party notices\n\nCroon's administration panel")
        ->and($markdown)->toContain("## @tiptap/core 3.32.2\n\nLicense: MIT\n\n```text\nMIT, Tiptap\n```")
        ->and($markdown)->toContain("## vue 3.5.0\n\nLicense: MIT\n\n```text\nThe MIT License\n\nCopyright (c) Evan You\n```")
        ->and($markdown)->not->toContain('Not a license.');
});

it('mentions vendor/ only for a product that ships PHP packages', function (): void {
    $list = noticesModules(['bare/package.json' => '{"name":"bare","version":"1.0.0"}'], ['bare/index.js']);

    expect(ThirdPartyNotices::fromBundledModules('Croon', $list)->toMarkdown())->toContain('such as those in `vendor/`')
        ->and(ThirdPartyNotices::fromBundledModules('Croon Pro', $list, vendor: false)->toMarkdown())->toContain("Croon Pro's administration panel includes the following packages, each under its own license, whose texts follow.\n\n## bare")
        ->and(ThirdPartyNotices::fromBundledModules('Croon Pro', $list, vendor: false)->toMarkdown())->not->toContain('vendor/');
});

it('names a package without a license file or a declared license', function (): void {
    $list = noticesModules(['bare/package.json' => '{"name":"bare","version":"1.0.0"}'], ['bare/index.js']);

    expect(ThirdPartyNotices::fromBundledModules('Croon', $list)->toMarkdown())->toEndWith("## bare 1.0.0\n\nLicense: not declared\n");
});

it('fences a license text longer than any run of backticks in it', function (): void {
    $list = noticesModules([
        'odd/package.json' => '{"name":"odd","version":"1.0.0","license":"MIT"}',
        'odd/LICENSE' => "Use ```code``` freely.",
    ], ['odd/index.js']);

    expect(ThirdPartyNotices::fromBundledModules('Croon', $list)->toMarkdown())->toContain("````text\nUse ```code``` freely.\n````");
});

it('refuses a list that is not one of modules', function (): void {
    $folder = TemporaryInstallation::create()->storage('notices');
    mkdir($folder, 0777, true);
    file_put_contents($folder . '/modules.json', '{"not":"a list"}');

    ThirdPartyNotices::fromBundledModules('Croon', $folder . '/modules.json');
})->throws(RuntimeException::class, 'is not a list of bundled modules');
