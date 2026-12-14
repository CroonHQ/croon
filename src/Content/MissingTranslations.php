<?php

declare(strict_types=1);

namespace Croon\Content;

use Croon\Schema\Field;
use Croon\Schema\Model;
use Croon\Schema\Schema;

/**
 * Finds published records whose required translated fields have no value in
 * a language, before that language is made public: sites would then show
 * those values empty, or in the primary language for records written in
 * it. Only records whose published version is in that language count:
 * those that follow every language, and those whose list holds it. Records are read model by model in small batches; only
 * models with a required translated field are read at all.
 */
final readonly class MissingTranslations
{
    /** Record IDs kept as samples of each model. */
    public const int SAMPLES = 20;

    /** Records read at a time. */
    private const int BATCH = 200;

    public function __construct(
        private RecordRepository $records,
        private RecordValues $values,
    ) {}

    /**
     * Published records lacking a required value in `$locale`: their total,
     * and per model their count with up to `SAMPLES` record IDs.
     *
     * @return array{total: int, models: list<array{modelId: string, count: int, samples: list<string>}>}
     */
    public function inPublished(Schema $schema, string $locale): array
    {
        $total = 0;
        $models = [];

        foreach ($schema->models() as $model) {
            if (! self::needsTranslation($model)) {
                continue;
            }

            $count = 0;
            $samples = [];
            $after = null;

            do {
                $batch = $this->records->batch($model->id, $after, self::BATCH);

                foreach ($batch as $record) {
                    if (
                        $record->published !== null
                        && RecordLocales::includes($record->publishedLocales, $locale, $schema)
                        && $this->values->missingInLocale($model, $schema, $locale, $record->published)
                    ) {
                        $count++;

                        if (count($samples) < self::SAMPLES) {
                            $samples[] = $record->id;
                        }
                    }

                    $after = $record->id;
                }
            } while (count($batch) === self::BATCH);

            if ($count > 0) {
                $total += $count;
                $models[] = ['modelId' => $model->id, 'count' => $count, 'samples' => $samples];
            }
        }

        return ['total' => $total, 'models' => $models];
    }

    /**
     * Blocks live inside other records and forms are never translated, so
     * only collections and singletons are read, and
     * only those with translated fields: required ones, or ones whose
     * blocks may hold required values.
     */
    private static function needsTranslation(Model $model): bool
    {
        return $model->kind->holdsContent()
            && array_filter($model->fields, static fn(Field $field): bool => $field->localized) !== [];
    }
}
