<?php

declare(strict_types=1);

namespace Croon\Build;

/**
 * Compares two lists of the extension contract's signatures (as the
 * contract test writes them, a line for each interface, class, or enum
 * with its members indented below) and names what would break a package
 * made for the first one. Within a major version there must be nothing:
 * a Pro released for 1.0 keeps running on every later 1.x.
 */
final readonly class ContractChanges
{
    /**
     * What `$current` removes or changes of `$saved`, and the methods it adds
     * to interfaces that packages implement, whose classes would lack them.
     * An optional parameter added at the end of a method Croon implements
     * breaks nobody who calls it.
     *
     * @return list<string>
     */
    public static function breaking(string $saved, string $current): array
    {
        $breaking = [];
        $now = self::members($current);

        foreach (self::members($saved) as $owner => $members) {
            if (! isset($now[$owner])) {
                $breaking[] = "removed or changed: {$owner}";

                continue;
            }

            $implemented = self::implementedByPackages($owner);

            foreach ($members as $member) {
                $kept = in_array($member, $now[$owner], true)
                    || (! $implemented && array_filter($now[$owner], static fn(string $candidate): bool => self::onlyAddsOptional($member, $candidate)) !== []);

                if (! $kept) {
                    $breaking[] = "removed or changed: {$owner} › {$member}";
                }
            }

            foreach ($implemented ? array_diff($now[$owner], $members) : [] as $member) {
                $breaking[] = "added to an interface packages implement: {$owner} › {$member}";
            }
        }

        return $breaking;
    }

    /**
     * The members of each interface, class, and enum, by its own line.
     *
     * @return array<string, list<string>>
     */
    private static function members(string $signatures): array
    {
        $members = [];
        $owner = '';

        foreach (explode("\n", trim($signatures)) as $line) {
            if (! str_starts_with($line, ' ')) {
                $owner = $line;
                $members[$owner] = [];
            } else {
                $members[$owner][] = trim($line);
            }
        }

        return $members;
    }

    private static function implementedByPackages(string $owner): bool
    {
        return preg_match('/^interface (\S+)/', $owner, $match) === 1
            && ! in_array($match[1], ExtensionContract::IMPLEMENTED_BY_CROON, true);
    }

    /**
     * Whether `$current` is the method `$saved` with more parameters after
     * its own, all of them with a default.
     */
    private static function onlyAddsOptional(string $saved, string $current): bool
    {
        $end = strrpos($saved, ')');

        if ($end === false) {
            return false;
        }

        $start = substr($saved, 0, $end);
        $rest = substr($saved, $end);

        if (! str_starts_with($current, $start) || ! str_ends_with($current, $rest) || strlen($current) <= strlen($saved)) {
            return false;
        }

        $added = substr($current, $end, -strlen($rest));

        if (! str_ends_with($start, '(')) {
            if (! str_starts_with($added, ', ')) {
                return false;
            }

            $added = substr($added, 2);
        }

        return array_filter(explode(', ', $added), static fn(string $parameter): bool => ! str_contains($parameter, ' = ')) === [];
    }
}
