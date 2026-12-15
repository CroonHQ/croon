<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Croon\Content\Record;
use Croon\Content\RecordLocales;
use Croon\Content\RecordRepository;
use Croon\Schema\CanonicalJson;
use Croon\Schema\Conversions\ConversionPlan;
use Croon\Schema\Conversions\ConvertedVersion;
use Croon\Schema\Conversions\ValueOutcome;
use Croon\Schema\Field;
use Croon\Schema\FieldTypes\ContainsBlocks;
use Croon\Schema\FieldTypes\FieldTypes;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;
use Croon\Schema\Validations\Validations;
use LogicException;

/**
 * Converts one field's stored values in both versions of a record, as a
 * conversion plan says: to count what would happen (`check()`) and to
 * store it (`rewrite()`). Field conversions and the migrations that replay
 * them on other installations both go through it, so a value converts
 * the same way wherever it is converted.
 *
 * A field of a block model has no values of its own: they live in the
 * blocks of that model that records hold, in their fields or inside other
 * blocks. Converting it rewrites the field in each of those blocks, at any
 * depth, and the record's fields that hold them.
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
        private FieldTypes $types,
    ) {}

    /**
     * The field's values of both versions of `$record` converted, in the
     * record's languages under `$schema` (the schema before the
     * conversion); null for a version that is not published.
     *
     * @return array{0: ConvertedVersion, 1: ConvertedVersion|null}
     */
    public function convert(Record $record, Schema $schema, ConversionPlan $plan): array
    {
        if ($plan->model->kind === ModelKind::Block) {
            $fields = $schema->model($record->modelId)->fields ?? [];

            return [
                $this->inBlocks($record->draft, $fields, $schema, $plan),
                $record->published === null ? null : $this->inBlocks($record->published, $fields, $schema, $plan),
            ];
        }

        $field = $plan->from->id;
        $draft = $plan->convertStored($record->draft[$field] ?? null, $this->records, RecordLocales::codes($record->draftLocales, $schema));
        $published = $record->published === null
            ? null
            : $plan->convertStored($record->published[$field] ?? null, $this->records, RecordLocales::codes($record->publishedLocales, $schema));

        return [
            ConvertedVersion::ofField($field, $record->draft[$field] ?? null, $draft),
            $published === null ? null : ConvertedVersion::ofField($field, $record->published[$field] ?? null, $published),
        ];
    }

    /**
     * Stores the converted values and reindexes the record under
     * `$schema`, the schema after the conversion.
     */
    public function rewrite(Record $record, Schema $schema, ConversionPlan $plan, ConvertedVersion $draft, ?ConvertedVersion $published): void
    {
        $model = $record->modelId === $plan->model->id ? $plan->model : $schema->model($record->modelId);
        $converted = self::converted($record, $draft, $published);
        $this->records->rewrite($record, $model ?? throw new LogicException(sprintf('Model "%s" does not exist.', $record->modelId)), $schema, $converted->draft, $converted->published);
    }

    /**
     * The record with the converted values in place, as it would be
     * stored; nothing is written.
     */
    public static function converted(Record $record, ConvertedVersion $draft, ?ConvertedVersion $published): Record
    {
        return new Record(
            $record->id,
            $record->modelId,
            self::replaced($record->draft, $draft->fields),
            $record->published === null || $published === null ? $record->published : self::replaced($record->published, $published->fields),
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
    public function check(string $jobId, string $scope, ConversionPlan $plan, array $report, array $path, string $recordId, ConvertedVersion $draft, ?ConvertedVersion $published): array
    {
        $outcome = self::worst($draft, $published);
        $values = [...$draft->values, ...$published->values ?? []];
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
     * when that is the one it changes most; for a field of a block model,
     * the value of the block that fared worst. Long texts and lists are
     * shortened. Examples hold stored values, so `jobs.*` show them only to
     * actors who may read the model's records (`JobView`).
     *
     * @param  array<string, mixed>  $report
     * @param  list<string>  $path
     * @return array<string, mixed>
     */
    public static function example(array $report, array $path, Record $record, ConvertedVersion $draft, ?ConvertedVersion $published): array
    {
        $outcome = self::worst($draft, $published);
        $examples = JobReport::path($report, [...$path, 'examples']);
        $examples = is_array($examples) ? array_values($examples) : [];

        if (($outcome !== ValueOutcome::Changed && $outcome !== ValueOutcome::Cleared) || count($examples) >= self::EXAMPLES) {
            return $report;
        }

        $shown = $draft->outcome === $outcome || $published === null ? $draft : $published;
        $examples[] = ['id' => $record->id, 'from' => self::shortened($shown->before), 'to' => self::shortened($shown->after)];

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
    public static function worst(ConvertedVersion $draft, ?ConvertedVersion $published): ?ValueOutcome
    {
        if ($draft->outcome === null || $published?->outcome === null) {
            return $draft->outcome ?? $published?->outcome;
        }

        return $draft->outcome->worst($published->outcome);
    }

    /**
     * One version's values (`$values`, of a record whose model has
     * `$fields`) with the field of the plan's block model converted in
     * every block of that model they hold. Only the fields that hold such
     * a block are rewritten. Fields of blocks are never translated, so
     * their values are listed under no language.
     *
     * @param  array<string, mixed>  $values
     * @param  list<Field>  $fields
     */
    private function inBlocks(array $values, array $fields, Schema $schema, ConversionPlan $plan): ConvertedVersion
    {
        $found = new BlockValues();
        $rewritten = [];

        foreach ($fields as $field) {
            $stored = $values[$field->id] ?? null;
            $count = $found->count;

            if ($stored === null) {
                continue;
            }

            $converted = $field->localized && is_array($stored)
                ? array_map(fn(mixed $value): mixed => $this->inField($field, $value, $schema, $plan, $found), $stored)
                : $this->inField($field, $stored, $schema, $plan, $found);

            if ($found->count > $count) {
                $rewritten[$field->id] = $converted;
            }
        }

        return new ConvertedVersion(
            $rewritten,
            $found->outcome,
            array_map(static fn(mixed $value): array => ['', $value], $found->values),
            $found->before,
            $found->after,
        );
    }

    /**
     * A stored value of `$field` with the plan's field converted in the
     * blocks it holds and in those inside them; a value that holds no
     * blocks comes back as it is.
     */
    private function inField(Field $field, mixed $value, Schema $schema, ConversionPlan $plan, BlockValues $found): mixed
    {
        $type = $this->types->find($field->type);

        if ($value === null || ! $type instanceof ContainsBlocks) {
            return $value;
        }

        $blocks = [];

        foreach ($type->blocks($value, $field->settings) as $block) {
            foreach ($schema->model($block['type'])->fields ?? [] as $inner) {
                $stored = $block['values'][$inner->id] ?? null;

                if ($stored === null) {
                    continue;
                }

                if ($block['type'] !== $plan->model->id || $inner->id !== $plan->from->id) {
                    $block['values'][$inner->id] = $this->inField($inner, $stored, $schema, $plan, $found);

                    continue;
                }

                $converted = $plan->convertValue($stored, $this->records);
                $found->add($stored, $converted);

                if ($converted->value === null) {
                    unset($block['values'][$inner->id]);
                } else {
                    $block['values'][$inner->id] = $converted->value;
                }
            }

            $blocks[] = $block;
        }

        return $type->withBlocks($value, $blocks, $field->settings);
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
     * Stored values with the fields of `$fields` replaced, or removed when
     * none is left.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function replaced(array $values, array $fields): array
    {
        foreach ($fields as $fieldId => $value) {
            if ($value === null) {
                unset($values[$fieldId]);
            } else {
                $values[$fieldId] = $value;
            }
        }

        return $values;
    }
}
