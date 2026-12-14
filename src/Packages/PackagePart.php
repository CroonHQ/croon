<?php

declare(strict_types=1);

namespace Croon\Packages;

/**
 * What an import can take from a package, each chosen on its own:
 * `project` (schema files and project settings), `content` (records,
 * assets, folders), and, from a complete package that carries them,
 * `people` and `secrets`.
 */
enum PackagePart: string
{
    case Project = 'project';
    case Content = 'content';
    case People = 'people';
    case Secrets = 'secrets';

    /**
     * Whether it is one of the encrypted parts, read with the package's password.
     */
    public function isPrivate(): bool
    {
        return $this === self::People || $this === self::Secrets;
    }

    /**
     * The file in the package that holds a private part.
     */
    public function privateFile(): string
    {
        return match ($this) {
            self::People => 'private/users.json',
            self::Secrets => 'private/secrets.json',
            default => '',
        };
    }

    /**
     * The parts a package holds, by what its manifest says it contains.
     *
     * @param  array<string, bool>  $contains
     * @return list<self>
     */
    public static function containedIn(array $contains): array
    {
        return array_values(array_filter([
            ($contains['project'] ?? false) ? self::Project : null,
            ($contains['content'] ?? false) ? self::Content : null,
            ($contains['users'] ?? false) ? self::People : null,
            ($contains['secrets'] ?? false) ? self::Secrets : null,
        ]));
    }
}
