<?php

declare(strict_types=1);

namespace Croon\Build;

/**
 * A third-party package a release ships, as its software bill of
 * materials lists it (`BillOfMaterials`): a Composer package of `vendor/`
 * or an npm package compiled into the panel, with its version, its
 * Package URL, and its license as the package declares it.
 */
final readonly class ThirdPartyPackage
{
    public const string COMPOSER = 'composer';

    public const string NPM = 'npm';

    /**
     * SPDX license identifiers a component may name as its `id`
     * (CycloneDX accepts only those of the SPDX list there): the common
     * ones of PHP and JavaScript packages. Any other license, or a
     * declared text that is no identifier, is listed by its `name`.
     */
    private const array SPDX_IDS = [
        '0BSD', 'AFL-3.0', 'Apache-2.0', 'Artistic-2.0', 'BlueOak-1.0.0', 'BSD-2-Clause', 'BSD-3-Clause',
        'BSL-1.0', 'CC-BY-3.0', 'CC-BY-4.0', 'CC0-1.0', 'EPL-1.0', 'EPL-2.0', 'GPL-2.0-only',
        'GPL-2.0-or-later', 'GPL-3.0-only', 'GPL-3.0-or-later', 'ISC', 'LGPL-2.1-only', 'LGPL-2.1-or-later',
        'LGPL-3.0-only', 'LGPL-3.0-or-later', 'MIT', 'MIT-0', 'MPL-2.0', 'OFL-1.1', 'PHP-3.01',
        'Python-2.0', 'Unicode-3.0', 'Unicode-DFS-2016', 'Unlicense', 'WTFPL', 'Zlib',
    ];

    /** Words that make a license an SPDX expression rather than one license. */
    private const string EXPRESSION = '/\s(OR|AND|WITH)\s|[()]/';

    /**
     * @param  self::COMPOSER|self::NPM  $type
     * @param  string|null  $group  the Composer vendor or the npm scope (`@tiptap`), or null
     * @param  string|null  $license  an SPDX expression, a single license, or null when undeclared
     */
    public function __construct(
        public string $type,
        public ?string $group,
        public string $name,
        public string $version,
        public ?string $license,
    ) {}

    /**
     * The Package URL (purl) that identifies the package in vulnerability
     * databases: `pkg:composer/symfony/routing@v7.4.1`,
     * `pkg:npm/%40tiptap/core@3.32.2`, each part percent-encoded.
     */
    public function purl(): string
    {
        $namespace = $this->group === null ? '' : rawurlencode($this->group) . '/';

        return 'pkg:' . $this->type . '/' . $namespace . rawurlencode($this->name) . '@' . rawurlencode($this->version);
    }

    /**
     * The package as a CycloneDX component.
     *
     * @return array<string, mixed>
     */
    public function toComponent(): array
    {
        $component = ['type' => 'library', 'bom-ref' => $this->purl()];

        if ($this->group !== null) {
            $component['group'] = $this->group;
        }

        $component += ['name' => $this->name, 'version' => $this->version];
        $licenses = $this->licenses();

        if ($licenses !== []) {
            $component['licenses'] = $licenses;
        }

        return $component + ['purl' => $this->purl()];
    }

    /**
     * The license as CycloneDX writes it: an SPDX identifier as `id`, an
     * expression as `expression`, and anything else by `name`.
     *
     * @return list<array<string, mixed>>
     */
    private function licenses(): array
    {
        return match (true) {
            $this->license === null => [],
            in_array($this->license, self::SPDX_IDS, true) => [['license' => ['id' => $this->license]]],
            preg_match(self::EXPRESSION, $this->license) === 1 => [['expression' => $this->license]],
            default => [['license' => ['name' => $this->license]]],
        };
    }
}
