<?php

declare(strict_types=1);

namespace Croon\Operations\Seo;

use Croon\Config\Environment;
use Croon\Seo\SeoDefaults;

/**
 * How the SEO operations answer: the defaults, with maps as JSON objects
 * even when empty, whether the site is kept out of search results now,
 * and the environment that decides it when `noIndex` is not set.
 */
final class SeoDefaultsAnswer
{
    /**
     * @return array{defaults: array<string, mixed>, noIndex: bool, environment: string}
     */
    public static function of(SeoDefaults $defaults, Environment $environment): array
    {
        $stored = $defaults->toArray();

        return [
            'defaults' => [
                ...$stored,
                'locales' => (object) array_map(static fn(array $locale): object => (object) $locale, $stored['locales']),
            ],
            'noIndex' => $defaults->noIndexIn($environment),
            'environment' => $environment->value,
        ];
    }
}
