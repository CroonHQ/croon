<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Croon\Content\Record;
use Croon\Content\RecordLocales;
use Croon\Content\RecordRepository;
use Croon\Schema\CanonicalJson;
use Croon\Schema\Conversions\ConversionPlan;
use Croon\Schema\Conversions\ConvertedField;
use Croon\Schema\Conversions\ValueOutcome;
use Croon\Schema\Schema;
use Croon\Schema\Validations\Validations;

/**
 * Converts one field's stored values in both versions of a record, as a
 * conversion plan says: to count what would happen (`check()`) and to
 * store it (`rewrite()`). Field conversions and the migrations that replay
 * them on other installations both go through it, so a value converts
 * the same way wherever it is converted.
 */
final readonly class RecordConversion
{
    /** Records of a check whose values before and after its report keeps. */
    private const int EXAMPLES = 3;

    /** Characters kept of each text of those values. */
    private const int EXAMPLE_LENGTH = 160;

    public function __construct(
        private RecordRepository $records,
        private JobRepository $jobs,
        private Validations $validations,
    ) {}

    /**
     * The field's values of both versions of `$record` converted, in the
     * record's languages under `$schema`; null for a version that is not
     * published.
     *
     * @return array{0: ConvertedField, 1: ConvertedField|null}
     */
    public function convert(Record $record, Schema $schema, ConversionPlan $plan): array
    {
        $draft = $plan->convertStored($record->draft[$plan->from->id] ?? null, $this->records, RecordLocales::codes($record->draftLocales, $schema));
        $published = $record->published === null
            ? null
            : $plan->convertStored($record->published[$plan->from->id] ?? null, $this->records, RecordLocales::codes($record->publishedLocales, $schema));

        return [$draft, $published];
    }

    /**
     * Stores the converted values and reindexes the record under the
     * model after the conversion.
     */
    public function rewrite(Record $record, Schema $schema, ConversionPlan $plan, ConvertedField $draft, ?ConvertedField $published): void
    {
        $converted = self::converted($record, $plan, $draft, $published);
        $this->records->rewrite($record, $plan->model, $schema, $converted->draft, $converted->published);
    }

    /**
     * The record with the converted values in place, as it would be
     * stored; nothing is written.
     */
    public static function converted(Record $record, ConversionPlan $plan, ConvertedField $draft, ?ConvertedField $published): Record
    {
        return new Record(
            $record->id,
            $record->modelId,
            self::replaced($record->draft, $plan->from->id, $draft->stored),
            $record->published === null || $published === null ? $record->published : self::replaced($record->published, $plan->from->id, $published->stored),
            $record->createdAt,
            $record->updatedAt,
            $record->publishedAt,
            $record->draftLocales,
            $record->publishedLocales,
            $record->createdBy,
            $record->updatedBy,
            $record->firstPublishedAt,
            $record->position,
            publishedUpdatedAt: $record->publishedUpdatedAt,
        );
    }

    /**
     * Counts a checked record under `$path` of the report: its outcome
     * (`records.kept`, `changed`, `cleared`), whether its converted values
     * clash with another record's in a field that stays unique
     * (`uniqueConflicts`), and whether they break a validation the field
     * keeps (`invalid`). Values are claimed for the job under `$scope`, so
     * each converted field of one job compares only with itself.
     *
     * @param  array<string, mixed>  $report
     * @param  list<string>  $path
     * @return array<string, mixed>
     */
    public function check(string $jobId, string $scope, ConversionPlan $plan, array $report, array $path, string $recordId, ConvertedField $draft, ?ConvertedField $published): array
    {
        $outcome = self::worst($draft, $published);
        $values = [...self::valuesOf($draft), ...self::valuesOf($published)];
        $rules = array_diff_key($plan->to->validations, ['unique' => true]);
        $clashesWith = null;
        $invalid = false;

        if ($outcome !== null) {
            $report = JobReport::sample($report, [...$path, 'records', $outcome->value], $recordId);
        }

        foreach ($values as [$locale, $value]) {
            $invalid = $invalid || $this->validations->check($value, $rules) !== null;

            if ($plan->to->hasValidation('unique')) {
                $key = $scope . $locale . "\0" . (is_int($value) || is_float($value) ? 'n' . (float) $value : CanonicalJson::encode($value));
                $clashesWith ??= $this->jobs->claimValue($jobId, hash('xxh128', $key), $recordId);
            }
        }

        if ($clashesWith !== null) {
            $report = JobReport::sample($report, [...$path, 'uniqueConflicts'], $recordId, $clashesWith);
        }

        return $invalid ? JobReport::sample($report, [...$path, 'invalid'], $recordId) : $report;
    }

    /**
     * Keeps the value of `$record` before and after the conversion among the
     * `examples` under `$path` of the report when the conversion rewrites or
     * clears it, for the first `EXAMPLES` such records, so the report can
     * show what the rewrite does: the draft's, or the published version's
     * when that is the one it changes most. Long texts and lists are
     * shortened. Examples hold stored values, so `jobs.*` show them only to
     * actors who may read the model's records (`JobView`).
     *
     * @param  array<string, mixed>  $report
     * @param  list<string>  $path
     * @return array<string, mixed>
     */
    public static function example(array $report, array $path, ConversionPlan $plan, Record $record, ConvertedField $draft, ?ConvertedField $published): array
    {
        $outcome = self::worst($draft, $published);
        $examples = JobReport::path($report, [...$path, 'examples']);
        $examples = is_array($examples) ? array_values($examples) : [];

        if (($outcome !== ValueOutcome::Changed && $outcome !== ValueOutcome::Cleared) || count($examples) >= self::EXAMPLES) {
            return $report;
        }

        $field = $plan->from->id;
        [$before, $after] = $draft->outcome === $outcome || $published === null
            ? [$record->draft[$field] ?? null, $draft->stored]
            : [$record->published[$field] ?? null, $published->stored];
        $examples[] = ['id' => $record->id, 'from' => self::shortened($before), 'to' => self::shortened($after)];

        return JobReport::withPath($report, [...$path, 'examples'], $examples);
    }

    /**
     * The report of a check before its first record: nothing counted yet.
     *
     * @return array{records: array{kept: array{count: int, samples: list<string>}, changed: array{count: int, samples: list<string>}, cleared: array{count: int, samples: list<string>}}, uniqueConflicts: array{count: int, samples: list<string>}, invalid: array{count: int, samples: list<string>}}
     */
    public static function emptyCheck(): array
    {
        return [
            'records' => ['kept' => JobReport::tally(), 'changed' => JobReport::tally(), 'cleared' => JobReport::tally()],
            'uniqueConflicts' => JobReport::tally(),
            'invalid' => JobReport::tally(),
        ];
    }

    /**
     * The outcome of a record: that of its version that fared worst, or
     * null when neither had a value.
     */
    public static function worst(ConvertedField $draft, ?ConvertedField $published): ?ValueOutcome
    {
        if ($draft->outcome === null || $published?->outcome === null) {
            return $draft->outcome ?? $published?->outcome;
        }

        return $draft->outcome->worst($published->outcome);
    }

    /**
     * @return list<array{0: string, 1: mixed}> converted values with their language
     */
    private static function valuesOf(?ConvertedField $version): array
    {
        $values = [];

        foreach ($version === null ? [] : $version->values as $locale => $value) {
            $values[] = [$locale, $value];
        }

        return $values;
    }

    /**
     * A stored value cut short enough to show: texts to `EXAMPLE_LENGTH`
     * characters, lists and maps to their first entries, a few levels deep.
     */
    private static function shortened(mixed $value, int $depth = 0): mixed
    {
        if (is_string($value)) {
            return mb_strlen($value) > self::EXAMPLE_LENGTH ? mb_substr($value, 0, self::EXAMPLE_LENGTH) . '…' : $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        if ($depth >= 3) {
            return '…';
        }

        $shortened = array_map(static fn(mixed $item): mixed => self::shortened($item, $depth + 1), array_slice($value, 0, 5, true));

        return array_is_list($value) ? array_values($shortened) : (object) $shortened;
    }

    /**
     * Stored values with the field's value replaced, or removed when none is left.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function replaced(array $values, string $fieldId, mixed $value): array
    {
        if ($value === null) {
            unset($values[$fieldId]);

            return $values;
        }

        $values[$fieldId] = $value;

        return $values;
    }
}
