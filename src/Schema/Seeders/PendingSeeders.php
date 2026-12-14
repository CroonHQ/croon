<?php

declare(strict_types=1);

namespace Croon\Schema\Seeders;

use Croon\Content\Record;
use Croon\Content\RecordRepository;
use Croon\Content\RecordTitle;
use Croon\Content\RecordValidity;
use Croon\Content\RecordValues;
use Croon\Content\UniqueValues;
use Croon\Media\AssetRepository;
use Croon\Media\ChunkedUploads;
use Croon\Media\FileTypes;
use Croon\Media\UnreadableFile;
use Croon\Project\ProjectSettingsRepository;
use Croon\Schema\CanonicalJson;
use Croon\Schema\Field;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\Schema;

/**
 * The production seeders this installation has not run: those in
 * `schema/seeders/` whose record it does not have (by UUID) and which it
 * has not recorded (`SeederLog`), checked against the schema files, the
 * schema they are created with once applied. Create only if it does not
 * exist: a seeder whose record is here is never pending, whatever the
 * record holds now.
 *
 * Each is checked as saving the record would check it: its model must be
 * in the files (`model_missing`), its values valid for that model's
 * fields (`values_invalid`, with the `errors`; a draft may lack required
 * values, as drafts do), unique where the fields say so against the
 * records here and the other pending seeders (`not_unique`), and the
 * assets it carries but this installation lacks must have their file
 * (`asset_missing`), one an upload of it would accept: its name, the
 * project's upload size, and a type the media library takes
 * (`asset_invalid`). Languages the project does not have are left out of
 * the record, with a note (`locales_dropped`), as are the values of
 * fields its model no longer has; a record left with none of its
 * languages cannot be created (`locales_unknown`). A singleton that
 * already has its record will be skipped, with a note
 * (`singleton_exists`). Relations are not looked up: a record that
 * points at one this installation lacks keeps the link, as one pointing
 * at a deleted record does.
 *
 * They come in the order they run: file order, but a seeder that another
 * pending one links to comes first, so the records it points at are
 * created before it where the links allow (a cycle keeps file order).
 */
final readonly class PendingSeeders
{
    public function __construct(
        private SeederFiles $files,
        private SeederLog $log,
        private RecordRepository $records,
        private RecordValidity $validity,
        private RecordValues $values,
        private UniqueValues $unique,
        private AssetRepository $assets,
        private FileTypes $types,
        private ProjectSettingsRepository $settings,
    ) {}

    /**
     * The pending seeders, checked against `$schema`, in the order they
     * run, and the errors of the seeder files that do not read.
     *
     * @return array{seeders: list<PendingSeeder>, errors: array<string, string>}
     */
    public function find(Schema $schema): array
    {
        $read = $this->files->read();
        $ids = array_map(static fn(Seeder $seeder): string => $seeder->id, $read['seeders']);
        $existing = $this->records->findMany($ids);
        $recorded = $this->log->recorded($ids);
        $pending = [];

        foreach ($read['seeders'] as $seeder) {
            if (! isset($existing[$seeder->id]) && ! isset($recorded[$seeder->id])) {
                $pending[] = $this->check($seeder, $schema);
            }
        }

        return ['seeders' => $this->ordered(self::againstEachOther($pending), $schema), 'errors' => $read['errors']];
    }

    /**
     * One seeder the apply job pinned, read again from its file and
     * checked as `find()` checks it (but against the other seeders); null
     * when its file is gone or does not read. Whether it already ran is
     * the caller's to know.
     */
    public function one(string $file, Schema $schema): ?PendingSeeder
    {
        $seeder = $this->files->readOne($file);

        return $seeder === null ? null : $this->check($seeder, $schema);
    }

    /**
     * How many seeders are pending, read from their files without checking
     * them against the schema, and the errors of the files that do not
     * read: cheap enough for every status request.
     *
     * @return array{count: int, errors: array<string, string>}
     */
    public function count(): array
    {
        $read = $this->files->read();
        $ids = array_map(static fn(Seeder $seeder): string => $seeder->id, $read['seeders']);
        $done = $this->records->findMany($ids) + $this->log->recorded($ids);

        return ['count' => count(array_diff_key(array_flip($ids), $done)), 'errors' => $read['errors']];
    }

    /**
     * The record a seeder makes, as it would be created and published.
     */
    public static function record(PendingSeeder $pending): Record
    {
        $seeder = $pending->seeder;

        return new Record(
            $seeder->id,
            $seeder->modelId,
            $pending->values,
            $seeder->published ? $pending->values : null,
            '',
            '',
            null,
            $pending->locales,
            $seeder->published ? $pending->locales : null,
            position: $seeder->position,
            sample: $seeder->sample,
        );
    }

    private function check(Seeder $seeder, Schema $schema): PendingSeeder
    {
        $model = $schema->model($seeder->modelId);

        if ($model === null || ! $model->kind->holdsContent()) {
            return new PendingSeeder($seeder, null, $seeder->values, $seeder->locales, '', [['code' => 'model_missing', 'modelId' => $seeder->modelId]], []);
        }

        $notes = [];
        $problems = [];
        $codes = $schema->localeCodes();
        $dropped = array_values(array_diff($seeder->locales ?? [], $codes));
        $locales = $seeder->locales === null ? null : array_values(array_intersect($seeder->locales, $codes));
        $values = self::values($seeder->values, $model, $codes);

        if ($locales === []) {
            $problems[] = ['code' => 'locales_unknown', 'locales' => $dropped];
        } elseif ($dropped !== []) {
            $notes[] = ['code' => 'locales_dropped', 'locales' => $dropped];
        }

        $pending = new PendingSeeder($seeder, $model, $values, $locales === [] ? null : $locales, '', [], []);
        $record = self::record($pending);
        $errors = $this->validity->errors($record, $model, $schema);

        // A draft may lack what publishing needs, as drafts do.
        if (! $seeder->published) {
            $errors = array_filter($errors, static fn(string $code): bool => $code !== 'required');
        }

        if ($errors !== []) {
            $problems[] = ['code' => 'values_invalid', 'errors' => $errors];
        }

        $here = $this->assets->findMany(array_map(static fn(SeederAsset $asset): string => $asset->id, $seeder->assets));

        foreach ($seeder->assets as $asset) {
            $problem = isset($here[$asset->id]) ? null : $this->assetProblem($asset);

            if ($problem !== null) {
                $problems[] = $problem;
            }
        }

        if ($model->kind === ModelKind::Singleton && $this->records->countForModel($model->id) > 0) {
            $notes[] = ['code' => 'singleton_exists'];
        } else {
            $clashes = $this->unique->clashes($model, $values, null);

            if ($clashes !== []) {
                $problems[] = ['code' => 'not_unique', 'errors' => $clashes];
            }
        }

        return new PendingSeeder($seeder, $model, $values, $pending->locales, RecordTitle::of($record, $model, $schema), $problems, $notes);
    }

    /**
     * Why an asset this installation lacks cannot be created from its file,
     * as an upload of it would be refused; null when it can.
     *
     * @return array<string, mixed>|null
     */
    private function assetProblem(SeederAsset $asset): ?array
    {
        $path = $this->files->path(SeederFiles::FOLDER . '/' . $asset->file);

        if (! is_file($path)) {
            return ['code' => 'asset_missing', 'asset' => $asset->id, 'file' => $asset->file];
        }

        $errors = ChunkedUploads::problems($path, $asset->name, $this->settings->get()->maxUploadBytes());

        try {
            $errors += $this->types->detect($path, basename($asset->file)) === null ? ['type' => 'unsupported_type'] : [];
        } catch (UnreadableFile) {
            $errors['type'] = 'invalid_file';
        }

        return $errors === [] ? null : ['code' => 'asset_invalid', 'asset' => $asset->id, 'file' => $asset->file, 'errors' => $errors];
    }

    /**
     * The seeders with a value of a unique field that an earlier one in the
     * list holds too, for the same model, field, and language, marked
     * `not_unique`: they would clash with each other once created.
     *
     * @param  list<PendingSeeder>  $pending
     * @return list<PendingSeeder>
     */
    private static function againstEachOther(array $pending): array
    {
        $taken = [];
        $checked = [];

        foreach ($pending as $seeder) {
            $model = $seeder->model;
            $errors = [];

            foreach ($model === null ? [] : $model->fields as $field) {
                $value = $seeder->values[$field->id] ?? null;

                if ($model === null || $value === null || ! $field->hasValidation('unique')) {
                    continue;
                }

                foreach ($field->localized && is_array($value) ? $value : ['' => $value] as $locale => $one) {
                    $key = CanonicalJson::encode([$model->id, $field->id, (string) $locale, $one]);

                    if (isset($taken[$key])) {
                        $errors[$locale === '' ? $field->apiKey : "{$field->apiKey}.{$locale}"] = 'not_unique';
                    }

                    $taken[$key] = true;
                }
            }

            $checked[] = $errors === [] ? $seeder : new PendingSeeder($seeder->seeder, $model, $seeder->values, $seeder->locales, $seeder->title, [...$seeder->problems, ['code' => 'not_unique', 'errors' => $errors]], $seeder->notes);
        }

        return $checked;
    }

    /**
     * The values of fields the model has, without the languages the
     * project does not have.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $codes
     * @return array<string, mixed>
     */
    private static function values(array $values, Model $model, array $codes): array
    {
        $kept = [];

        foreach ($model->fields as $field) {
            if (! array_key_exists($field->id, $values)) {
                continue;
            }

            $value = $values[$field->id];
            $value = $field->localized && is_array($value) ? array_intersect_key($value, array_flip($codes)) : $value;

            if ($value !== []) {
                $kept[$field->id] = $value;
            }
        }

        return $kept;
    }

    /**
     * The seeders in the order they run: those another one links to first.
     *
     * @param  list<PendingSeeder>  $pending
     * @return list<PendingSeeder>
     */
    private function ordered(array $pending, Schema $schema): array
    {
        $byId = [];

        foreach ($pending as $seeder) {
            $byId[$seeder->seeder->id] = $seeder;
        }

        $ordered = [];
        $visiting = [];
        $visit = function (PendingSeeder $seeder) use (&$visit, &$ordered, &$visiting, $byId, $schema): void {
            $id = $seeder->seeder->id;

            if (isset($ordered[$id]) || isset($visiting[$id])) {
                return;
            }

            $visiting[$id] = true;

            foreach ($this->targets($seeder, $schema) as $target) {
                if (isset($byId[$target])) {
                    $visit($byId[$target]);
                }
            }

            $ordered[$id] = $seeder;
        };

        foreach ($pending as $seeder) {
            $visit($seeder);
        }

        return array_values($ordered);
    }

    /**
     * The records a seeder's values link to.
     *
     * @return list<string>
     */
    private function targets(PendingSeeder $seeder, Schema $schema): array
    {
        if ($seeder->model === null) {
            return [];
        }

        $apiKeys = array_map(static fn(Field $field): string => $field->apiKey, $seeder->model->fields);
        $ids = [];

        foreach ($this->values->references($seeder->model, $schema, $seeder->values, $apiKeys) as ['ids' => $found]) {
            $ids = [...$ids, ...$found];
        }

        return array_values(array_unique($ids));
    }
}
