<?php

declare(strict_types=1);

namespace Croon\Packages;

/**
 * Typed reads of what package jobs keep as JSON between batches (their
 * working data, their report), by path: a value that is missing or of
 * another type reads as empty, which is what a job starting anew holds.
 */
final class JobData
{
    /**
     * @param  array<mixed>  $data
     */
    public static function int(array $data, string ...$path): int
    {
        $value = self::at($data, $path);

        return is_int($value) ? $value : 0;
    }

    /**
     * @param  array<mixed>  $data
     */
    public static function text(array $data, string ...$path): ?string
    {
        $value = self::at($data, $path);

        return is_string($value) ? $value : null;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    public static function map(array $data, string ...$path): array
    {
        $value = self::at($data, $path);

        return is_array($value) ? array_filter($value, is_string(...), ARRAY_FILTER_USE_KEY) : [];
    }

    /**
     * Arrays listed at `$path`, others left out.
     *
     * @param  array<mixed>  $data
     * @return list<array<mixed>>
     */
    public static function arrays(array $data, string ...$path): array
    {
        $value = self::at($data, $path);

        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }

    /**
     * Texts listed at `$path`, others left out.
     *
     * @param  array<mixed>  $data
     * @return list<string>
     */
    public static function texts(array $data, string ...$path): array
    {
        $value = self::at($data, $path);

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * Texts by text key at `$path`, others left out.
     *
     * @param  array<mixed>  $data
     * @return array<string, string>
     */
    public static function textMap(array $data, string ...$path): array
    {
        $texts = [];

        foreach (self::map($data, ...$path) as $key => $value) {
            if (is_string($value)) {
                $texts[$key] = $value;
            }
        }

        return $texts;
    }

    /**
     * Whole numbers by text key at `$path`, others left out.
     *
     * @param  array<mixed>  $data
     * @return array<string, int>
     */
    public static function counts(array $data, string ...$path): array
    {
        $counts = [];

        foreach (self::map($data, ...$path) as $key => $value) {
            if (is_int($value)) {
                $counts[$key] = $value;
            }
        }

        return $counts;
    }

    /**
     * @param  array<mixed>  $data
     * @param  array<string>  $path
     */
    private static function at(array $data, array $path): mixed
    {
        $value = $data;

        foreach ($path as $key) {
            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return $value;
    }
}
