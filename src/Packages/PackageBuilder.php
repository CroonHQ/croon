<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Application;
use Croon\Backups\ArchivedFile;
use Croon\Backups\BackupBuilder;
use Croon\Backups\BackupFailed;
use Croon\Backups\BackupSources;
use Croon\Backups\ListedFiles;
use Croon\Backups\ZipProgress;
use Croon\Backups\ZipWriter;
use Croon\Config\Config;
use Croon\Content\RecordRepository;
use Croon\Install\Requirements;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Media\AssetFolder;
use Croon\Media\AssetFolderRepository;
use Croon\Media\AssetRepository;
use Croon\Media\MediaFiles;
use Croon\Operations\OperationConflict;
use Croon\Paths;
use Croon\Project\ProjectSettingsEditor;
use Croon\Schema\Field;
use Croon\Schema\LiveSchema;
use Croon\Schema\ModelKind;
use Croon\Support\Uuid;
use DateTimeImmutable;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use SplFileObject;
use Throwable;

/**
 * Makes an export package as a job (`packages.create`), batch by batch, as
 * a backup is made and with the same pieces (`ZipWriter`, `ListedFiles`,
 * work files cut back after a failed batch), one at a time with backups
 * (their subject is shared: `backup_running`):
 *
 * 1. Starting writes what must not wait. A complete package's password
 *    seals its ID into the check the installer opens and, when the admin
 *    opts in, the people and secrets into work files (`PasswordBox`), so
 *    the password is never stored. It also picks the Croon release to
 *    carry, when asked (`PackageRelease`), the models whose records go
 *    (those holding personal data only when asked), and the files to add
 *    (`schema/`, the logo).
 * 2. `documents`: the project settings and the media folder tree.
 * 3. `records`: each model's records in ID order, a JSON line each
 *    (`PackageRecord`), into `content/records/{apiKey}.jsonl`.
 * 4. `assets`: every asset (`PackageAsset`) into `content/assets.jsonl`,
 *    listing its original among the files to add when the media library
 *    goes too.
 * 5. `files`: the files listed, from the job's checkpoint.
 * 6. `release`: the release picked, downloaded and verified, when asked.
 * 7. `finish`: the sealed private parts, `manifest.json`, and the central
 *    directory; the package moves to `storage/packages/`, and packages
 *    beyond the number of backups to keep are deleted, oldest first, among
 *    the types its maker handles (`PackageStore::prune()`).
 *
 * Records and assets are read from the database as they are when their
 * batch runs: an export of a site being edited is consistent per record,
 * not as a whole, as a MySQL backup is per table.
 */
final readonly class PackageBuilder
{
    public const string KIND = 'packages.create';

    /** Records or assets read at a time. */
    private const int PAGE = 100;

    public function __construct(
        private Paths $paths,
        private Config $config,
        private JobRepository $jobs,
        private PackageStore $store,
        private LiveSchema $schema,
        private RecordRepository $records,
        private AssetRepository $assets,
        private AssetFolderRepository $folders,
        private MediaFiles $media,
        private ProjectSettingsEditor $project,
        private ProjectSettingsPart $settings,
        private PeoplePart $people,
        private SecretsPart $secrets,
        private PackageRelease $release,
        private LoggerInterface $logger,
    ) {}

    /**
     * Starts an export. A complete package needs a password, which seals
     * here its check and the people and secrets it carries, and is forgotten.
     * `$prunes`, the types its maker handles: when it ends, only older
     * packages of those types are deleted to keep the number kept. The
     * submissions of forms go only `$withForms`, when the maker reads every
     * form.
     *
     * @param  array{version: string, manifestUrl: string, archiveUrl: string}|null  $release  the release to carry, as `PackageRelease::choose()` chose it
     * @param  list<PackageType>  $prunes
     *
     * @throws OperationConflict `backup_running` while a backup or another export runs; `encryption_unavailable` without libsodium
     * @throws BackupFailed `write_failed`
     */
    public function start(PackageOptions $options, #[SensitiveParameter] ?string $password, ?array $release, string $actorId, array $prunes, DateTimeImmutable $now, bool $withForms): Job
    {
        if ($options->needsPassword() && ! PasswordBox::available()) {
            throw new OperationConflict('encryption_unavailable');
        }

        $release = $options->release && $options->type === PackageType::Complete ? $release : null;

        $schema = $this->schema->load();
        $models = [];
        $excluded = [];
        $total = 0;

        foreach ($options->type->hasContent() ? $schema->orderedModels() : [] as $model) {
            if ($model->kind === ModelKind::Block) {
                continue;
            }

            // Forms' submissions go only with personal data, and only from someone who reads every form.
            if (($model->personalData && ! $options->personalData) || ($model->kind->holdsSubmissions() && ! $withForms)) {
                $excluded[] = ['id' => $model->id, 'apiKey' => $model->apiKey];

                continue;
            }

            $models[] = ['id' => $model->id, 'apiKey' => $model->apiKey, 'fields' => array_map(static fn(Field $field): string => $field->id, $model->fields)];
            $total += $this->records->countForModel($model->id);
        }

        $total += $options->type->hasContent() ? $this->assets->count() : 0;
        $file = PackageStore::nameFor($now);
        $job = $this->jobs->create(
            self::KIND,
            BackupBuilder::SUBJECT,
            JobState::Converting,
            $options->toArray(),
            $total,
            $actorId,
            ['file' => $file, 'type' => $options->type->value, 'stage' => 'documents', 'bytes' => 0],
        ) ?? throw new OperationConflict('backup_running');

        // Work files of exports that ended without finishing; an import's are its own.
        $this->store->removeStaleWork(array_map(static fn(Job $active): string => $active->id, $this->jobs->inStates(JobState::active(), [self::KIND, PackageImport::KIND])));
        $files = new WorkLines($this->store->workPath($job->id, 'files'), 0);
        $settings = $options->type->hasProject() ? $this->settings->export() : null;

        foreach ($options->type->hasProject() ? (new BackupSources($this->paths))->schema() : [] as $path) {
            $files->pair($path, $this->paths->root . '/' . $path);
        }

        foreach ($settings['files'] ?? [] as [$path, $source]) {
            $files->pair($path, $source);
        }

        $counts = ['schemaFiles' => $options->type->hasProject() ? count((new BackupSources($this->paths))->schema()) : 0];
        $packageId = Uuid::v7();
        [$box, $check] = $options->needsPassword() ? $this->seal($job, $options, $packageId, (string) $password, $counts) : [null, null];

        return $this->jobs->save($job->advanced(null, 0, $total, $job->report, [
            'stage' => 'documents',
            'packageId' => $packageId,
            'check' => $check === null ? null : base64_encode($check),
            'release' => $release,
            'models' => $models,
            'excluded' => $excluded,
            'schemaHash' => $schema->hash(),
            'box' => $box?->toArray(),
            'counts' => $counts,
            'files' => $files->bytes(),
            'prunes' => array_map(static fn(PackageType $type): string => $type->value, $prunes),
        ]));
    }

    /**
     * Runs one batch of an export within `$limits`.
     */
    public function run(Job $job, BatchLimits $limits): Job
    {
        $zip = null;

        try {
            $published = $this->store->find(self::fileOf($job));

            if ($published !== null) {
                return $this->complete($job, $job->report, $published);
            }

            $zip = ZipWriter::open($this->store->workPath($job->id, 'zip'), ZipProgress::fromArray(self::section($job->data, 'zip')));

            return $this->advance($job, $zip, $limits);
        } catch (BackupFailed $exception) {
            return $job->withError($exception->reason);
        } catch (Throwable $exception) {
            $this->logger->error('A package export batch failed: ' . $exception->getMessage(), ['exception' => $exception]);

            return $job->withError('unexpected');
        } finally {
            $zip?->close();
        }
    }

    /**
     * Seals the package ID into the check the installer opens, and the
     * people and secrets the options ask for into work files, which it
     * counts; returns the box whose salt and cost the manifest keeps, and
     * the check.
     *
     * @param  array<string, int>  $counts
     * @return array{PasswordBox, string}
     *
     * @throws BackupFailed
     */
    private function seal(Job $job, PackageOptions $options, string $packageId, #[SensitiveParameter] string $password, array &$counts): array
    {
        $box = PasswordBox::create();
        $key = $box->key($password);

        try {
            $check = PasswordBox::seal($packageId, $key);
            $parts = [];

            if ($options->users) {
                $people = $this->people->export();
                $parts['users'] = $people;
                $counts['users'] = count($people['users']);
                $counts['roles'] = count($people['roles']);
            }

            if ($options->secrets) {
                $secrets = $this->secrets->export();
                $parts['secrets'] = $secrets;
                $counts['webhooks'] = count($secrets['webhooks']);
                $counts['tokens'] = count($secrets['apiTokens']) + count($secrets['contentTokens']);
            }

            foreach ($parts as $name => $data) {
                $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

                if (@file_put_contents($this->store->workPath($job->id, $name), PasswordBox::seal($json, $key)) === false) {
                    throw new BackupFailed('write_failed', 'Could not write the sealed part of the package.');
                }
            }
        } finally {
            sodium_memzero($key);
        }

        return [$box, $check];
    }

    /**
     * @throws BackupFailed
     */
    private function advance(Job $job, ZipWriter $zip, BatchLimits $limits): Job
    {
        $options = PackageOptions::fromArray($job->input);
        $data = $job->data;
        $stage = is_string($data['stage'] ?? null) ? $data['stage'] : 'documents';
        $listed = new ListedFiles($this->store->workPath($job->id, 'list'), is_int($data['listed'] ?? null) ? $data['listed'] : 0);
        $files = new WorkLines($this->store->workPath($job->id, 'files'), is_int($data['files'] ?? null) ? $data['files'] : 0);
        $processed = $job->processed;
        $total = $job->total;
        $done = 0;

        if ($stage === 'documents') {
            if ($options->type->hasProject()) {
                $listed->add($zip->addString(ProjectSettingsPart::FILE, self::encode($this->settings->export()['settings']), time()));
            }

            if ($options->type->hasContent()) {
                $folders = array_map(static fn(AssetFolder $folder): array => [
                    'id' => $folder->id,
                    'parentId' => $folder->parentId,
                    'name' => $folder->name,
                ], $this->folders->all());
                $listed->add($zip->addString('content/folders.json', self::encode($folders), time()));
                $data['counts'] = [...self::counts($data), 'folders' => count($folders)];
            }

            $stage = $options->type->hasContent() ? 'records' : 'files';
        }

        while ($stage === 'records' && $limits->allows($done)) {
            [$finished, $data, $read] = $this->records($job, $zip, $listed, $data);
            [$processed, $done] = [$processed + $read, $done + max(1, $read)];
            $stage = $finished ? 'assets' : 'records';
        }

        while ($stage === 'assets' && $limits->allows($done)) {
            [$finished, $data, $read] = $this->assets($job, $zip, $listed, $files, $options->media, $data);
            [$processed, $done] = [$processed + $read, $done + max(1, $read)];
            $stage = $finished ? 'files' : 'assets';
        }

        if ($stage === 'files') {
            $count = $this->lineCount($files);
            $index = JobData::int($data, 'fileIndex');

            if (! isset($data['fileCount'])) {
                $total += $count;
                $data['fileCount'] = $count;
            }

            $list = new SplFileObject($files->path, 'rb');
            $list->seek($index);

            while ($index < $count && $limits->allows($done)) {
                $line = $list->current();
                [$path, $source] = WorkLines::readPair(is_string($line) ? $line : '');
                is_file($source) ? $listed->add($zip->addFile($path, $source)) : $listed->skip($path, 'missing');
                $list->next();
                [$index, $processed, $done] = [$index + 1, $processed + 1, $done + 1];
            }

            $data['fileIndex'] = $index;
            $stage = $index >= $count ? (is_array($data['release'] ?? null) ? 'release' : 'finish') : 'files';
        }

        while ($stage === 'release' && $limits->allows($done)) {
            [$finished, $data] = $this->addRelease($job, $zip, $listed, $data, $limits);
            [$stage, $done] = [$finished ? 'finish' : 'release', $done + 1];
        }

        $report = [...$job->report, 'stage' => $stage, 'bytes' => $zip->progress()->archiveBytes];

        if ($stage === 'finish' && $limits->allows($done)) {
            return $this->finish($job, $options, $zip, $listed, $data, $report, $processed);
        }

        $data['stage'] = $stage;
        $data['zip'] = $zip->progress()->toArray();
        $data['listed'] = $listed->bytes();
        $data['files'] = $files->bytes();

        return $job->advanced(null, $processed, max($total, $processed), $report, $data);
    }

    /**
     * Writes the next page of records of the current model; once the model
     * has no more, adds its file to the archive and moves to the next one.
     * Returns whether every model is done, the job's data, and how many
     * records it read.
     *
     * @param  array<string, mixed>  $data
     * @return array{bool, array<string, mixed>, int}
     *
     * @throws BackupFailed
     */
    private function records(Job $job, ZipWriter $zip, ListedFiles $listed, array $data): array
    {
        $models = self::models($data, 'models');
        $index = JobData::int($data, 'model');
        $model = $models[$index] ?? null;

        if ($model === null) {
            return [true, $data, 0];
        }

        $lines = new WorkLines($this->store->workPath($job->id, "records{$index}"), JobData::int($data, 'recordLines'));
        $after = is_string($data['after'] ?? null) ? $data['after'] : null;
        $page = $this->records->batch($model['id'], $after, self::PAGE);

        foreach ($page as $record) {
            $lines->json(PackageRecord::toArray($record));
            $after = $record->id;
        }

        $counted = JobData::counts($data, 'recordCounts');
        $counted[$model['id']] = ($counted[$model['id']] ?? 0) + count($page);
        $data['recordCounts'] = $counted;

        if (count($page) < self::PAGE) {
            $listed->add($zip->addFile("content/records/{$model['apiKey']}.jsonl", $lines->path));
            [$data['model'], $data['after'], $data['recordLines']] = [$index + 1, null, 0];

            return [$index + 1 >= count($models), $data, count($page)];
        }

        [$data['after'], $data['recordLines']] = [$after, $lines->bytes()];

        return [false, $data, count($page)];
    }

    /**
     * Writes the next page of assets, listing their originals among the
     * files to add when the media library goes too; once there are no
     * more, adds `content/assets.jsonl`. Returns as `records()`.
     *
     * @param  array<string, mixed>  $data
     * @return array{bool, array<string, mixed>, int}
     *
     * @throws BackupFailed
     */
    private function assets(Job $job, ZipWriter $zip, ListedFiles $listed, WorkLines $files, bool $media, array $data): array
    {
        $lines = new WorkLines($this->store->workPath($job->id, 'assets'), JobData::int($data, 'assetLines'));
        $after = is_string($data['assetAfter'] ?? null) ? $data['assetAfter'] : null;
        $page = $this->assets->batch($after, self::PAGE);

        foreach ($page as $asset) {
            $lines->json(PackageAsset::of($asset, $media)->toArray());
            $after = $asset->id;

            if ($media) {
                $this->media->settle($asset);
                $files->pair(PackageAsset::pathOf($asset), $this->media->originalPath($asset));
            }
        }

        $data['counts'] = [...self::counts($data), 'assets' => (self::counts($data)['assets'] ?? 0) + count($page)];

        if (count($page) < self::PAGE) {
            $listed->add($zip->addFile('content/assets.jsonl', $lines->path));
            [$data['assetAfter'], $data['assetLines']] = [null, $lines->bytes()];

            return [true, $data, count($page)];
        }

        [$data['assetAfter'], $data['assetLines']] = [$after, $lines->bytes()];

        return [false, $data, count($page)];
    }

    /**
     * Downloads the release `start()` was given, a step per batch: its
     * signed manifest, then the archive in ranges until it is whole; once
     * verified, both go into the archive and it returns true.
     *
     * @param  array<string, mixed>  $data
     * @return array{bool, array<string, mixed>}
     *
     * @throws BackupFailed `release_unavailable`, `write_failed`
     */
    private function addRelease(Job $job, ZipWriter $zip, ListedFiles $listed, array $data, BatchLimits $limits): array
    {
        $release = self::section($data, 'release');
        $envelope = $this->store->workPath($job->id, 'release-manifest');
        $archive = $this->store->workPath($job->id, 'release-archive');
        $total = JobData::int($release, 'bytes');
        $sha256 = JobData::text($release, 'sha256');

        if ($sha256 === null) {
            $signed = $this->release->manifest([
                'version' => JobData::text($release, 'version') ?? '',
                'manifestUrl' => JobData::text($release, 'manifestUrl') ?? '',
                'archiveUrl' => JobData::text($release, 'archiveUrl') ?? '',
            ], $envelope);
            $data['release'] = [...$release, ...$signed, 'downloaded' => 0];

            return [false, $data];
        }

        $downloaded = $this->release->download(JobData::text($release, 'archiveUrl') ?? '', $archive, JobData::int($release, 'downloaded'), $total, $limits);
        $data['release'] = [...$release, 'downloaded' => $downloaded];

        if ($downloaded < $total) {
            return [false, $data];
        }

        PackageRelease::verify($archive, $total, $sha256);
        $listed->add($zip->addFile(PackageRelease::MANIFEST, $envelope));
        $listed->add($zip->addFile(PackageRelease::ARCHIVE, $archive));

        return [true, $data];
    }

    /**
     * Completes the archive with the sealed parts and the manifest, and
     * moves it into place.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $report
     *
     * @throws BackupFailed
     */
    private function finish(Job $job, PackageOptions $options, ZipWriter $zip, ListedFiles $listed, array $data, array $report, int $processed): Job
    {
        foreach (['users' => PackagePart::People, 'secrets' => PackagePart::Secrets] as $name => $part) {
            $sealed = $this->store->workPath($job->id, $name);

            if (is_file($sealed)) {
                $listed->add($zip->addFile($part->privateFile(), $sealed));
            }
        }

        [$archived] = $listed->all();
        $recordCounts = JobData::counts($data, 'recordCounts');
        $counts = self::counts($data);
        $counts['records'] = array_sum($recordCounts);
        $counts['mediaFiles'] = count(array_filter($archived, static fn(ArchivedFile $file): bool => str_starts_with($file->path, 'media/')));
        $box = is_array($data['box'] ?? null) ? PasswordBox::fromArray($data['box']) : null;
        $check = is_string($data['check'] ?? null) ? base64_decode($data['check'], true) : false;
        $settings = $this->project->get();
        $manifest = new PackageManifest(
            JobData::text($data, 'packageId') ?? Uuid::v7(),
            $options->type,
            str_replace(' ', 'T', $job->createdAt) . 'Z',
            Application::VERSION,
            ['installationId' => $this->config->installationId, 'name' => $settings->name, 'environment' => $this->config->environment->value],
            is_string($data['schemaHash'] ?? null) ? $data['schemaHash'] : null,
            ['php' => Requirements::MINIMUM_PHP, 'extensions' => [...Requirements::REQUIRED_EXTENSIONS, ...($box === null ? [] : ['sodium'])]],
            [
                'project' => $options->type->hasProject(),
                'content' => $options->type->hasContent(),
                'media' => $options->type->hasContent() && $options->media,
                'personalData' => $options->type->hasContent() && $options->personalData,
                'users' => $options->users,
                'secrets' => $options->secrets,
            ],
            $box,
            $counts,
            array_map(static fn(array $model): array => [...$model, 'records' => $recordCounts[$model['id']] ?? 0, 'fields' => JobData::texts($model, 'fields')], self::models($data, 'models')),
            array_map(static fn(array $model): array => ['id' => $model['id'], 'apiKey' => $model['apiKey']], self::models($data, 'excluded')),
            $archived,
            is_string($check) ? $check : null,
            JobData::text(self::section($data, 'release'), 'version'),
        );
        $zip->addString(PackageManifest::FILE, $manifest->toJson(), time());
        $zip->finish();
        $package = Package::of(self::fileOf($job), $manifest, Package::EXPORTED, $zip->progress()->archiveBytes, new DateTimeImmutable());
        $this->store->publish($this->store->workPath($job->id, 'zip'), $package);

        return $this->complete($job, $report, $package, $processed);
    }

    /**
     * Ends a job whose package is in place: keeps the number of packages
     * backups keep and removes the work files. Run again, it changes
     * nothing more.
     *
     * @param  array<string, mixed>  $report
     */
    private function complete(Job $job, array $report, Package $package, ?int $processed = null): Job
    {
        $importing = array_map(
            static fn(Job $import): string => is_string($import->input['file'] ?? null) ? $import->input['file'] : '',
            $this->jobs->inStates(JobState::active(), PackageImport::KIND),
        );
        $prunes = array_values(array_filter(array_map(PackageType::tryFrom(...), JobData::texts($job->data, 'prunes'))));
        $removed = $this->store->prune($this->project->get()->keepBackups, [$package->file, ...$importing], $prunes);
        $this->store->removeWork($job->id);
        $processed ??= $job->processed;

        return $job
            ->advanced(null, $processed, $processed, [...$report, 'stage' => 'done', 'bytes' => $package->bytes, 'package' => $package->toArray(), 'removed' => $removed], [])
            ->withState(JobState::Done);
    }

    /**
     * How many lines a work file holds.
     */
    private function lineCount(WorkLines $lines): int
    {
        $count = 0;
        $handle = @fopen($lines->path, 'rb');

        while ($handle !== false && ! feof($handle)) {
            $chunk = fread($handle, 1_048_576);
            $count += is_string($chunk) ? substr_count($chunk, "\n") : 0;
        }

        if ($handle !== false) {
            fclose($handle);
        }

        return $count;
    }

    private static function fileOf(Job $job): string
    {
        $file = $job->report['file'] ?? null;

        return is_string($file) ? $file : '';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, int>
     */
    private static function counts(array $data): array
    {
        return JobData::counts($data, 'counts');
    }

    /**
     * The models listed under `$key`, as `start()` wrote them, with the
     * IDs of their fields.
     *
     * @param  array<string, mixed>  $data
     * @return list<array{id: string, apiKey: string, fields: list<string>}>
     */
    private static function models(array $data, string $key): array
    {
        return array_map(static fn(array $model): array => [
            'id' => JobData::text($model, 'id') ?? '',
            'apiKey' => JobData::text($model, 'apiKey') ?? '',
            'fields' => JobData::texts($model, 'fields'),
        ], JobData::arrays($data, $key));
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<mixed>
     */
    private static function section(array $data, string $key): array
    {
        return is_array($data[$key] ?? null) ? $data[$key] : [];
    }
}
