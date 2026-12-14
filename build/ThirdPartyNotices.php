<?php

declare(strict_types=1);

namespace Croon\Build;

use RuntimeException;

/**
 * The license texts of the npm packages compiled into the panel, as the
 * `THIRD-PARTY-NOTICES.md` at the root of a release. Most of those
 * licenses ask that their copyright and permission notice travel with any
 * copy of the code, and compiling the panel strips them from its files;
 * the Composer packages of `vendor/` keep their own license files, so they
 * need no copy here. Read from the same list of modules as the software
 * bill of materials (`BillOfMaterials`). Used by `bin/write-notices`;
 * never shipped itself.
 */
final readonly class ThirdPartyNotices
{
    /** File names that hold a package's license or its notices. */
    private const string LICENSE_FILE = '/^(licen[cs]e|copying|notice)([.-].*)?$/i';

    /**
     * @param  list<array{package: ThirdPartyPackage, texts: list<string>}>  $entries
     * @param  bool  $vendor  whether the product ships PHP packages in `vendor/`, which the
     *                        document then says keep their own license files (Croon does; a
     *                        package such as Croon Pro, whose code is only its own, does not)
     */
    public function __construct(public string $product, public array $entries, public bool $vendor = true) {}

    /**
     * The notices of the packages a panel build compiled in, from the list
     * of modules that build wrote, sorted by name.
     *
     * @param  bool  $vendor  whether the product ships PHP packages in `vendor/` (see the constructor)
     *
     * @throws RuntimeException when the list or a package cannot be read
     */
    public static function fromBundledModules(string $product, string $bundledModules, bool $vendor = true): self
    {
        $entries = array_map(
            static fn(string $folder): array => ['package' => BillOfMaterials::npmPackage($folder), 'texts' => self::licenseTexts($folder)],
            BillOfMaterials::npmPackageFolders($bundledModules),
        );
        usort($entries, static fn(array $a, array $b): int => [self::title($a['package']), $a['package']->version] <=> [self::title($b['package']), $b['package']->version]);

        return new self($product, $entries, $vendor);
    }

    /** The document, in Markdown. */
    public function toMarkdown(): string
    {
        $lines = [
            '# Third-party notices',
            '',
            "{$this->product}'s administration panel includes the following packages, each under its own license, whose texts follow."
                . ($this->vendor ? ' Packages that ship whole, such as those in `vendor/`, keep their license files in their own folders.' : ''),
        ];

        foreach ($this->entries as $entry) {
            $package = $entry['package'];
            $lines[] = '';
            $lines[] = '## ' . self::title($package) . ' ' . $package->version;
            $lines[] = '';
            $lines[] = 'License: ' . ($package->license ?? 'not declared');

            foreach ($entry['texts'] as $text) {
                $fence = str_repeat('`', max(3, self::longestRun($text) + 1));
                array_push($lines, '', $fence . 'text', rtrim($text), $fence);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * The texts of a package's license and notice files, in name order.
     *
     * @return list<string>
     */
    private static function licenseTexts(string $folder): array
    {
        $names = array_values(array_filter(
            scandir($folder) ?: [],
            static fn(string $name): bool => preg_match(self::LICENSE_FILE, $name) === 1 && is_file($folder . '/' . $name),
        ));
        sort($names);

        return array_map(static function (string $name) use ($folder): string {
            $text = file_get_contents($folder . '/' . $name);

            if ($text === false) {
                throw new RuntimeException("{$folder}/{$name} cannot be read.");
            }

            return $text;
        }, $names);
    }

    private static function title(ThirdPartyPackage $package): string
    {
        return $package->group === null ? $package->name : $package->group . '/' . $package->name;
    }

    /** The longest run of backticks in a text, so a fence never closes early. */
    private static function longestRun(string $text): int
    {
        preg_match_all('/`+/', $text, $runs);

        return max([0, ...array_map(strlen(...), $runs[0])]);
    }
}
