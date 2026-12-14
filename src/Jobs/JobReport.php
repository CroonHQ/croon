<?php

declare(strict_types=1);

namespace Croon\Jobs;

/**
 * Reads and writes nested counts of a job's report, such as
 * `records.kept`: each `{count, samples}` keeps up to `SAMPLES` record IDs.
 * Shared by the jobs that check records before changing them, so their
 * reports read alike. Path segments are names, never list positions.
 */
final class JobReport
{
    /** Record IDs kept as samples of each count. */
    public const int SAMPLES = 20;

    /**
     * @return array{count: int, samples: list<string>}
     */
    public static function tally(): array
    {
        return ['count' => 0, 'samples' => []];
    }

    /**
     * Counts one more record at `$path` of the report and keeps its ID (and
     * that of the record it clashes with) among the samples.
     *
     * @param  array<string, mixed>  $report
     * @param  non-empty-list<string>  $path
     * @return array<string, mixed>
     */
    public static function sample(array $report, array $path, string ...$recordIds): array
    {
        $tally = self::path($report, $path);
        $count = is_array($tally) && is_int($tally['count'] ?? null) ? $tally['count'] : 0;
        $samples = is_array($tally) && is_array($tally['samples'] ?? null) ? array_values(array_filter($tally['samples'], is_string(...))) : [];

        foreach ($recordIds as $id) {
            if (count($samples) < self::SAMPLES && ! in_array($id, $samples, true)) {
                $samples[] = $id;
            }
        }

        return self::withPath($report, $path, ['count' => $count + 1, 'samples' => $samples]);
    }

    /**
     * Adds one to the number at `$path`.
     *
     * @param  array<string, mixed>  $report
     * @param  non-empty-list<string>  $path
     * @return array<string, mixed>
     */
    public static function increment(array $report, array $path): array
    {
        $count = self::path($report, $path);

        return self::withPath($report, $path, (is_int($count) ? $count : 0) + 1);
    }

    /**
     * The number at `$path`, or the `count` of the tally there; 0 when
     * there is none.
     *
     * @param  array<string, mixed>  $report
     * @param  list<string>  $path
     */
    public static function count(array $report, array $path): int
    {
        $value = self::path($report, $path);
        $value = is_array($value) ? $value['count'] ?? null : $value;

        return is_int($value) ? $value : 0;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $path
     */
    public static function path(array $data, array $path): mixed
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

    /**
     * @param  array<string, mixed>  $data
     * @param  non-empty-list<string>  $path
     * @return array<string, mixed>
     */
    public static function withPath(array $data, array $path, mixed $value): array
    {
        $key = array_shift($path);

        if ($path === []) {
            $data[$key] = $value;

            return $data;
        }

        $data[$key] = self::withPath(is_array($data[$key] ?? null) ? array_filter($data[$key], is_string(...), ARRAY_FILTER_USE_KEY) : [], $path, $value);

        return $data;
    }
}
