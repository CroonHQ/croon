<?php

declare(strict_types=1);

namespace Croon\Packages;

use Croon\Auth\Actor;
use Croon\Auth\Permission;
use Croon\Backups\ArchivedFile;
use Croon\Backups\BackupFailed;
use Croon\Backups\BackupSources;
use Croon\Config\Environment;
use Croon\Content\Record;
use Croon\Content\RecordRepository;
use Croon\Jobs\BatchLimits;
use Croon\Jobs\Job;
use Croon\Jobs\JobRepository;
use Croon\Jobs\JobState;
use Croon\Media\AssetRepository;
use Croon\Operations\OperationConflict;
use Croon\Operations\OperationDenied;
use Croon\Operations\ResourceNotFound;
use Croon\Paths;
use Croon\Project\ProjectSettingsEditor;
use Croon\Schema\ApplicationOrigin;
use Croon\Schema\LiveSchema;
use Croon\Schema\Migrations\MigrationFiles;
use Croon\Schema\ModelKind;
use Croon\Schema\PendingChange;
use Croon\Schema\PendingChangeKind;
use Croon\Schema\PendingChanges;
use Croon\Schema\Schema;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Schema\SchemaLock;
use Croon\Schema\StartingSchema;
use Croon\Support\Clock;
use Croon\Validation\ValidationFailed;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Imports a package into this installation as a job (`packages.import`),
 * one at a time, in the job's usual steps:
 *
 * - **Inspecting** (`packages.inspect`, then `checking` batches): the
 *   package must be a complete archive with a manifest of this format,
 *   not from a newer major or minor version of Croon than this one
 *   (`package_newer`), whose requirements this server
 *   meets (`requirements`), and every entry must match its size and
 *   checksum (`package_damaged`, with the `problems`); a refused package
 *   ends the job `failed`. Then it previews, in batches, what importing
 *   would change (`report.preview`): the schema files that differ and the
 *   changes they would make here, the settings that would change, the
 *   records new, updated, and unchanged per model by UUID (one here that
 *   already is the package's is unchanged, see `ContentImport`), whether
 *   this installation's applied schema accepts them (`RecordCheck`), the
 *   assets new, updated, and unchanged, the people and secrets it carries,
 *   and the imports of this package recorded before. It then waits,
 *   `checked`. The project settings are imported only by those with the
 *   project permission: for an inspection started by anyone else, the
 *   preview marks them as not imported (`project.settingsUnavailable`,
 *   `admins_only`).
 * - **Confirming** (`packages.import`) picks the parts to take, refuses
 *   a part taken from this package before unless re-importing is
 *   confirmed (`package_imported`), content where the schema does not
 *   accept it (`schema_mismatch`), the project's files while changes are
 *   pending here (`changes_pending`), and, in production, content, people,
 *   or secrets without the project's name typed (`confirmation_required`).
 *   People and secrets are opened with the password there
 *   (`package_password`) and written in its transaction, so the password
 *   is never stored, and recorded in the registry at once. The settings go
 *   only when both whoever inspected and whoever confirms have the project
 *   permission; otherwise the import's result says they were left as they
 *   are (`result.project.settingsSkipped`).
 * - **Importing** (`converting` batches): the schema files that differ
 *   replace those of `schema/` under the schema lock, to be applied with
 *   the usual flow, and the project settings, when taken, are written; then
 *   folders, assets, and records are upserted by UUID (`ContentImport`),
 *   leaving those that already are the package's, a page at a time from
 *   the job's checkpoint; the project's files end their batch, so a batch
 *   that fails after them never writes them again. The last batch records
 *   the import (`PackageImports`).
 *
 * A restore (`startRestore()`, for an installation being installed from a
 * complete package, see `Croon\Install\PackageRestore`) verifies the
 * package the same way but previews nothing, since there is nothing here to
 * compare with; `confirmRestore()` takes the whole package, and its schema
 * files are applied directly as the starting schema (`StartingSchema`)
 * instead of waiting in Changes.
 *
 * A batch that cannot go on keeps the reason as the job's error, to be run
 * again or cancelled; what it wrote stays, and running it again writes the
 * same records and assets once more, by UUID.
 */
final readonly class PackageImport
{
    public const string KIND = 'packages.import';

    /** One import, or inspection waiting for one, at a time. */
    public const string SUBJECT = 'packages';

    /** Lines of a JSON Lines file read at a time. */
    private const int PAGE = 100;

    /** Problems kept in the report; the count covers them all. */
    private const int PROBLEMS = 20;

    public function __construct(
        private Paths $paths,
        private Environment $environment,
        private JobRepository $jobs,
        private PackageStore $store,
        private SchemaFiles $files,
        private LiveSchema $schema,
        private SchemaLock $lock,
        private PendingChanges $pending,
        private RecordRepository $records,
        private RecordCheck $check,
        private AssetRepository $assets,
        private ContentImport $content,
        private ProjectSettingsPart $settings,
        private ProjectSettingsEditor $project,
        private PeoplePart $people,
        private SecretsPart $secrets,
        private PackageImports $registry,
        private StartingSchema $starting,
        private Clock $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * Starts inspecting package `$file` for `$actor`, who may import its
     * project settings only with the project permission. An inspection
     * waiting for its confirmation is replaced, since it changed nothing,
     * unless it is of a package `$actor` may not handle: someone else's
     * work they may not see is never cancelled by them.
     *
     * @throws ResourceNotFound when there is no such package
     * @throws OperationConflict `import_running` while another import writes, or another's inspection `$actor` may not handle waits
     */
    public function start(string $file, Actor $actor): Job
    {
        if ($this->store->find($file) === null) {
            throw new ResourceNotFound(sprintf('Package "%s" does not exist.', $file));
        }

        foreach ($this->jobs->inStates(JobState::active(), self::KIND, lock: true) as $job) {
            if ($job->state === JobState::Converting || ! $this->store->typeOf($job)->handledBy($actor->access)) {
                throw new OperationConflict('import_running');
            }

            $this->jobs->save($job->withState(JobState::Cancelled));
            $this->store->removeWork($job->id);
        }

        return $this->jobs->create(self::KIND, self::SUBJECT, JobState::Checking, ['file' => $file, 'settings' => $actor->can(Permission::ManageProject)], 0, $actor->id, [
            'file' => $file,
            'stage' => 'verify',
            'problems' => [],
            'problemCount' => 0,
        ]) ?? throw new OperationConflict('import_running');
    }

    /**
     * Starts restoring package `$file` into this installation while it is
     * being installed from it: its entries are verified as an inspection
     * verifies them, and it then waits for `confirmRestore()`.
     *
     * @throws ResourceNotFound when there is no such package
     * @throws OperationConflict `import_running` while another import runs
     */
    public function startRestore(string $file, string $actorId): Job
    {
        if ($this->store->find($file) === null) {
            throw new ResourceNotFound(sprintf('Package "%s" does not exist.', $file));
        }

        return $this->jobs->create(self::KIND, self::SUBJECT, JobState::Checking, ['file' => $file, 'restore' => true], 0, $actorId, [
            'file' => $file,
            'restore' => true,
            'stage' => 'verify',
            'problems' => [],
            'problemCount' => 0,
        ]) ?? throw new OperationConflict('import_running');
    }

    /**
     * Runs one batch of an inspection or an import within `$limits`.
     */
    public function run(Job $job, BatchLimits $limits): Job
    {
        $file = is_string($job->input['file'] ?? null) ? $job->input['file'] : '';

        if ($this->store->find($file) === null) {
            return $job->withState(JobState::Failed)->withError('not_found');
        }

        try {
            $reader = PackageReader::open($this->store->path($file));
        } catch (PackageRefused $exception) {
            return $this->refused($job, $exception);
        }

        try {
            return $job->state === JobState::Checking ? $this->inspect($job, $reader, $limits) : $this->import($job, $reader, $limits);
        } catch (PackageRefused $exception) {
            return $this->refused($job, $exception);
        } catch (OperationConflict $exception) {
            return $job->withError($exception->reason);
        } catch (BackupFailed $exception) {
            return $job->withError($exception->reason);
        } catch (SchemaInvalid) {
            // A restore's schema files that do not read: the package is at fault, and running the
            // batch again writes them again, so the restore is cancelled and another package chosen.
            return $job->withError('files_invalid');
        } catch (Throwable $exception) {
            $this->logger->error('A package import batch failed: ' . $exception->getMessage(), ['exception' => $exception]);

            return $job->withError('unexpected');
        } finally {
            $reader->close();
        }
    }

    /**
     * Confirms an inspected import with the parts to take (all the package
     * has when empty), writing its people and secrets right away.
     *
     * @param  list<PackagePart>  $parts
     *
     * @throws OperationDenied `forms_forbidden` when the content holds submissions of a form and `$actor` does not reach every form
     * @throws OperationConflict `not_checked`, `package_imported` (with the earlier `imports`), `changes_pending`, `schema_mismatch` (with the `models`), `preview_stale`, `confirmation_required`, `package_password`, `encryption_unavailable`
     * @throws ValidationFailed `parts` → `invalid`; `password` → `required`
     */
    public function confirm(Job $job, array $parts, #[SensitiveParameter] ?string $password, ?string $confirmation, bool $reimport, Actor $actor): Job
    {
        if ($job->state !== JobState::Checked || self::isRestore($job)) {
            throw new OperationConflict('not_checked');
        }

        $preview = is_array($job->report['preview'] ?? null) ? $job->report['preview'] : [];
        $reader = PackageReader::open($this->store->path(is_string($job->input['file'] ?? null) ? $job->input['file'] : ''));

        try {
            $available = $reader->manifest->parts();
            $parts = $parts === [] ? $available : $parts;

            if (array_diff(array_map(static fn(PackagePart $part): string => $part->value, $parts), array_map(static fn(PackagePart $part): string => $part->value, $available)) !== []) {
                throw new ValidationFailed(['parts' => 'invalid']);
            }

            $this->assertAllowed($reader->manifest, $parts, $preview, $confirmation, $reimport);
            $private = $reader->openSealed($parts, $password);
            $manifest = $reader->manifest;
        } finally {
            $reader->close();
        }

        // Someone who does not read every form never writes their submissions.
        if (in_array(PackagePart::Content, $parts, true) && ! $actor->access->reachesAllForms()) {
            $schema = $this->schema->load();

            foreach (self::modelSummaries($preview) as $model) {
                if ($model['records'] > 0 && $schema->model($model['id'])?->kind->holdsSubmissions() === true) {
                    throw new OperationDenied('forms_forbidden');
                }
            }
        }

        $total = in_array(PackagePart::Content, $parts, true) ? array_sum(array_map(static fn(array $model): int => $model['records'], self::modelSummaries($preview))) + self::assetSummary($preview)['total'] : 0;
        $settings = self::offersSettings($job) && $actor->can(Permission::ManageProject);

        return $this->confirmed($job, $manifest, $parts, $private, $actor, $total, $settings);
    }

    /**
     * Confirms a verified restore: the whole package, with its people and
     * secrets only when `$password` is given (they are left out when it is
     * empty), written right away as `confirm()` writes them.
     *
     * @throws OperationConflict `not_checked`, `package_password`, `encryption_unavailable`
     */
    public function confirmRestore(Job $job, #[SensitiveParameter] ?string $password, Actor $actor): Job
    {
        if ($job->state !== JobState::Checked || ! self::isRestore($job)) {
            throw new OperationConflict('not_checked');
        }

        $reader = PackageReader::open($this->store->path(is_string($job->input['file'] ?? null) ? $job->input['file'] : ''));

        try {
            $manifest = $reader->manifest;
            $parts = array_values(array_filter($manifest->parts(), static fn(PackagePart $part): bool => ! $part->isPrivate() || ($password !== null && $password !== '')));
            $private = $reader->openSealed($parts, $password);
        } finally {
            $reader->close();
        }

        $total = array_sum(array_column($manifest->models, 'records')) + ($manifest->counts['assets'] ?? 0);

        return $this->confirmed($job, $manifest, $parts, $private, $actor, $total, settings: true);
    }

    /**
     * Writes the people and secrets opened, records them, and starts
     * importing the other parts, with the project settings when `$settings`.
     *
     * @param  list<PackagePart>  $parts
     * @param  array<string, array<mixed>>  $private
     */
    private function confirmed(Job $job, PackageManifest $manifest, array $parts, array $private, Actor $actor, int $total, bool $settings): Job
    {
        $result = [];

        if (isset($private[PackagePart::People->value])) {
            $result['people'] = $this->people->import($private[PackagePart::People->value], $actor);
        }

        if (isset($private[PackagePart::Secrets->value])) {
            $result['secrets'] = $this->secrets->import($private[PackagePart::Secrets->value], $actor->id);
        }

        // People and secrets are written now: they are recorded now, whatever becomes of the job.
        $actorData = ['type' => $actor->type->value, 'id' => $actor->id, 'name' => $actor->name];

        if ($result !== []) {
            $this->registry->record($manifest, array_keys($private), $job->id, $this->environment->value, $actorData, $result, $this->clock->now());
        }

        $names = array_map(static fn(PackagePart $part): string => $part->value, $parts);
        $content = in_array(PackagePart::Content, $parts, true);
        $stage = in_array(PackagePart::Project, $parts, true) ? 'project' : ($content ? 'folders' : 'finish');

        return $job
            ->withState(JobState::Converting)
            ->advanced(null, 0, $total, [...$job->report, 'stage' => $stage, 'parts' => $names, 'result' => $result], [
                'stage' => $stage,
                'parts' => $names,
                'settings' => $settings,
                'actor' => $actorData,
            ]);
    }

    /**
     * @param  list<PackagePart>  $parts
     * @param  array<mixed>  $preview
     *
     * @throws OperationConflict
     */
    private function assertAllowed(PackageManifest $manifest, array $parts, array $preview, ?string $confirmation, bool $reimport): void
    {
        $names = array_map(static fn(PackagePart $part): string => $part->value, $parts);
        $earlier = $this->registry->of($manifest->packageId);
        $taken = array_merge([], ...array_map(static fn(array $import): array => $import['parts'], $earlier));

        if (! $reimport && array_intersect($names, $taken) !== []) {
            throw new OperationConflict('package_imported', ['imports' => $earlier]);
        }

        if (in_array(PackagePart::Project, $parts, true) && $this->changesPending()) {
            throw new OperationConflict('changes_pending');
        }

        if (in_array(PackagePart::Content, $parts, true)) {
            if (JobData::text($preview, 'appliedHash') !== $this->schema->load()->hash()) {
                throw new OperationConflict('preview_stale');
            }

            $mismatch = array_values(array_filter(
                self::modelSummaries($preview),
                static fn(array $model): bool => $model['missing'] || $model['missingFields'] !== [] || $model['invalid'] > 0,
            ));

            if ($mismatch !== []) {
                throw new OperationConflict('schema_mismatch', ['models' => $mismatch]);
            }
        }

        $writesData = array_diff($names, [PackagePart::Project->value]) !== [];

        if ($writesData && $this->environment === Environment::Production && $confirmation !== $this->project->get()->name) {
            throw new OperationConflict('confirmation_required');
        }
    }

    /**
     * One batch of the inspection: the manifest's compatibility, then the
     * entries' checksums, then the preview.
     *
     * @throws PackageRefused
     */
    private function inspect(Job $job, PackageReader $reader, BatchLimits $limits): Job
    {
        $manifest = $reader->manifest;
        $data = $job->data;
        $report = $job->report;
        $stage = is_string($data['stage'] ?? null) ? $data['stage'] : 'verify';
        $index = JobData::int($data, 'index');
        $done = 0;

        if ($stage === 'verify') {
            if ($index === 0) {
                $manifest->assertReadable();
                $report['package'] = $this->store->find(is_string($job->input['file'] ?? null) ? $job->input['file'] : '')?->toArray();

                foreach (array_diff($reader->names(), array_map(static fn(ArchivedFile $file): string => $file->path, $manifest->files)) as $name) {
                    $report = self::problem($report, $name, 'unexpected');
                }
            }

            while ($index < count($manifest->files) && $limits->allows($done)) {
                $found = $reader->check($manifest->files[$index]);

                if ($found !== null) {
                    $report = self::problem($report, $manifest->files[$index]->path, $found);
                }

                [$index, $done] = [$index + 1, $done + 1];
            }

            if ($index < count($manifest->files)) {
                return $job->advanced(null, $index, count($manifest->files), $report, [...$data, 'stage' => 'verify', 'index' => $index]);
            }

            if (($report['problemCount'] ?? 0) !== 0) {
                return $job->advanced(null, $index, $index, $report, [])->withState(JobState::Failed)->withError('package_damaged');
            }

            // A restore has nothing here to compare with: it waits for its confirmation.
            if (self::isRestore($job)) {
                return $job->advanced(null, $index, $index, [...$report, 'stage' => 'checked'], [])->withState(JobState::Checked);
            }

            $report['preview'] = $this->previewStart($reader, self::offersSettings($job));
            $folders = $reader->manifest->contains['content'] ? $this->content->folderMap(self::folderEntries($reader)) : [];
            [$stage, $data] = ['preview', [...$data, 'stage' => 'preview', 'cursor' => ['part' => 'records', 'model' => 0, 'offset' => 0], 'folders' => $folders]];
        }

        $preview = is_array($report['preview'] ?? null) ? $report['preview'] : [];
        $cursor = is_array($data['cursor'] ?? null) ? $data['cursor'] : [];
        $processed = $job->processed;

        while (($cursor['part'] ?? 'done') !== 'done' && $limits->allows($done)) {
            [$preview, $cursor, $read] = $this->previewPage($reader, $preview, $cursor, JobData::textMap($data, 'folders'));
            [$processed, $done] = [$processed + $read, $done + max(1, $read)];
        }

        $report = [...$report, 'stage' => 'preview', 'preview' => $preview];

        if (($cursor['part'] ?? 'done') !== 'done') {
            return $job->advanced(null, $processed, max($job->total, $processed), $report, [...$data, 'cursor' => $cursor]);
        }

        return $job->advanced(null, $processed, $processed, [...$report, 'stage' => 'checked'], [])->withState(JobState::Checked);
    }

    /**
     * What the preview knows from the manifest and small entries: the
     * package, the project part (its settings marked as not imported unless
     * `$settings`), and the people and secrets it carries.
     *
     * @return array<string, mixed>
     *
     * @throws PackageRefused
     */
    private function previewStart(PackageReader $reader, bool $settings): array
    {
        $manifest = $reader->manifest;
        $applied = $this->schema->load();
        $models = [];

        foreach ($manifest->models as $model) {
            $here = $applied->model($model['id']);
            $models[] = ['id' => $model['id'], 'apiKey' => $model['apiKey'], 'label' => $here?->label, 'records' => $model['records'], 'new' => 0, 'updated' => 0, 'unchanged' => 0, 'missing' => $here === null, 'missingFields' => [], 'invalid' => 0, 'replacesSingleton' => false];
        }

        return [
            'parts' => array_map(static fn(PackagePart $part): string => $part->value, $manifest->parts()),
            'environment' => $this->environment->value,
            'confirmation' => $this->environment === Environment::Production ? $this->project->get()->name : null,
            'appliedHash' => $applied->hash(),
            'sameSchema' => $manifest->schemaHash === $applied->hash(),
            'project' => $manifest->contains['project'] ? [...$this->previewProject($reader, $applied), 'settingsUnavailable' => $settings ? null : 'admins_only'] : null,
            'content' => $manifest->contains['content'] ? [
                'models' => $models,
                'excluded' => $manifest->excluded,
                'assets' => ['total' => 0, 'new' => 0, 'updated' => 0, 'unchanged' => 0, 'missingFiles' => 0],
                'folders' => $manifest->counts['folders'] ?? 0,
                'media' => $manifest->contains['media'],
                'personalData' => $manifest->contains['personalData'],
            ] : null,
            'people' => $manifest->contains['users'] ? ['users' => $manifest->counts['users'] ?? 0, 'roles' => $manifest->counts['roles'] ?? 0] : null,
            'secrets' => $manifest->contains['secrets'] ? ['webhooks' => $manifest->counts['webhooks'] ?? 0, 'tokens' => $manifest->counts['tokens'] ?? 0] : null,
            'imports' => $this->registry->of($manifest->packageId),
        ];
    }

    /**
     * The schema files that differ from this installation's, the changes
     * they would make to its applied schema, with the package's migrations,
     * whether those could not be applied here (`blocked`), how many records
     * go with each model they remove (`removedRecords`, by model ID), and
     * the settings that would change.
     *
     * @return array<string, mixed>
     *
     * @throws PackageRefused
     */
    private function previewProject(PackageReader $reader, Schema $applied): array
    {
        $texts = [];
        $migrations = [];

        foreach (self::schemaEntries($reader->manifest) as $path => $file) {
            if ($path === 'schema/' . SchemaFiles::PROJECT_FILE || preg_match('#^schema/models/[^/]+\.json$#', $path) === 1) {
                $texts[self::relative($path)] = $reader->contents($path);
            } elseif (preg_match('#^schema/' . MigrationFiles::FOLDER . '/[^/]+\.json$#', $path) === 1) {
                $migrations[self::relative($path)] = $reader->contents($path);
            }
        }

        try {
            $found = $this->pending->preview($applied, $this->files->parse($texts), $migrations);
        } catch (SchemaInvalid) {
            $found = null;
        }

        $changes = $found['changes'] ?? [];
        $removedRecords = [];

        foreach ($changes as $change) {
            if ($change->kind === PendingChangeKind::ModelRemoved && $change->model !== null && $change->model->kind !== ModelKind::Block) {
                $removedRecords[$change->model->id] = $this->records->countForModel($change->model->id);
            }
        }

        $settings = $reader->has(ProjectSettingsPart::FILE) ? $reader->json(ProjectSettingsPart::FILE) : [];

        return [
            'files' => array_map(static fn(array $paths): array => array_map(self::relative(...), $paths), $this->schemaFileChanges($reader->manifest)),
            'valid' => $found !== null,
            'blocked' => $found['blocked'] ?? false,
            'changes' => array_map(static fn(PendingChange $change): array => $change->jsonSerialize(), $changes),
            'removedRecords' => (object) $removedRecords,
            'settings' => is_array($settings) ? $this->settings->changes($settings, ProjectSettingsPart::images($settings, $reader)) : [],
            'pending' => $this->changesPending(),
        ];
    }

    /**
     * Previews one page of records or assets from `$cursor`, and returns
     * the preview, where to go on, and how many lines it read. A record or
     * asset here counts as updated only when importing would change it.
     *
     * @param  array<mixed>  $preview
     * @param  array<mixed>  $cursor
     * @param  array<string, string>  $folders  where the package's folders would be here
     * @return array{array<mixed>, array<mixed>, int}
     *
     * @throws PackageRefused
     */
    private function previewPage(PackageReader $reader, array $preview, array $cursor, array $folders): array
    {
        $manifest = $reader->manifest;
        $offset = JobData::int($cursor, 'offset');

        if (($cursor['part'] ?? null) === 'records') {
            $index = JobData::int($cursor, 'model');
            $model = $manifest->models[$index] ?? null;

            if ($model === null || ! is_array($preview['content'] ?? null)) {
                return [$preview, ['part' => 'assets', 'offset' => 0], 0];
            }

            $page = $reader->lines("content/records/{$model['apiKey']}.jsonl", $offset, self::PAGE);
            $records = array_map(static fn(array $line): Record => self::recordOf($line['data'], $model['id']), $page['lines']);
            $here = $this->records->findMany(array_map(static fn(Record $record): string => $record->id, $records));
            $schema = $this->schema->load();
            $summaries = self::modelSummaries($preview);
            $summary = $summaries[$index] ?? throw new PackageRefused('package_invalid');
            $target = $schema->model($model['id']);

            // The record of a singleton replaces the one here, whatever its UUID.
            $singleton = $target?->kind === ModelKind::Singleton && $this->records->countForModel($target->id) > 0;

            foreach ($records as $record) {
                $existing = $here[$record->id] ?? null;
                $replacesOther = $singleton && $existing === null;
                $summary[match (true) {
                    $replacesOther => 'updated',
                    $existing === null => 'new',
                    default => ContentImport::changesRecord($existing, $record) ? 'updated' : 'unchanged',
                }]++;
                $summary['replacesSingleton'] = $summary['replacesSingleton'] || $replacesOther;

                if ($target !== null) {
                    $problems = $this->check->problems($record, $target, $schema, ($preview['sameSchema'] ?? false) !== true, $model['fields']);
                    $summary['missingFields'] = array_values(array_unique([...$summary['missingFields'], ...$problems['missingFields']]));
                    $summary['invalid'] += $problems['invalid'] ? 1 : 0;
                }
            }

            $summaries[$index] = $summary;
            $preview['content'] = [...JobData::map($preview, 'content'), 'models' => $summaries];
            $next = $page['done'] ? ['part' => 'records', 'model' => $index + 1, 'offset' => 0] : ['part' => 'records', 'model' => $index, 'offset' => end($page['lines'])['end'] ?? $offset];

            return [$preview, $next, count($records)];
        }

        if (! is_array($preview['content'] ?? null) || ! $reader->has('content/assets.jsonl')) {
            return [$preview, ['part' => 'done'], 0];
        }

        $page = $reader->lines('content/assets.jsonl', $offset, self::PAGE);
        $assets = array_map(static fn(array $line): PackageAsset => PackageAsset::read($line['data']) ?? throw new PackageRefused('package_invalid'), $page['lines']);
        $here = $this->assets->findMany(array_map(static fn(PackageAsset $asset): string => $asset->id, $assets));
        $summary = self::assetSummary($preview);

        foreach ($assets as $asset) {
            $existing = $here[$asset->id] ?? null;
            $file = self::carriedFile($reader, $asset);
            $folderId = $asset->folderId === null ? null : $folders[$asset->folderId] ?? null;
            $summary['total']++;
            $summary[match (true) {
                $existing === null => 'new',
                ContentImport::changesAsset($existing, $asset, $folderId, $file?->sha256) => 'updated',
                default => 'unchanged',
            }]++;
            $summary['missingFiles'] += $existing === null && $file === null ? 1 : 0;
        }

        $preview['content'] = [...JobData::map($preview, 'content'), 'assets' => $summary];
        $next = $page['done'] ? ['part' => 'done'] : ['part' => 'assets', 'offset' => end($page['lines'])['end'] ?? $offset];

        return [$preview, $next, count($assets)];
    }

    /**
     * One batch of the import, stage by stage.
     *
     * @throws PackageRefused
     * @throws OperationConflict
     * @throws BackupFailed
     * @throws SchemaInvalid when a restore's schema files do not read
     */
    private function import(Job $job, PackageReader $reader, BatchLimits $limits): Job
    {
        $data = $job->data;
        $report = $job->report;
        $result = JobData::map($report, 'result');
        $actor = self::actorOf($job);
        $stage = is_string($data['stage'] ?? null) ? $data['stage'] : 'finish';
        $content = in_array(PackagePart::Content->value, is_array($data['parts'] ?? null) ? $data['parts'] : [], true);
        $processed = $job->processed;
        $done = 0;

        // The project's files end their batch: once written they are pending
        // here, so a batch that failed after them must not write them again.
        if ($stage === 'project') {
            $restore = self::isRestore($job);
            $project = $this->importProject($reader, $actor['id'], $restore, ($data['settings'] ?? false) === true);
            $result['project'] = $restore ? [...$project, 'schema' => $this->starting->apply($job->id, $actor, ApplicationOrigin::Package)] : $project;
            $stage = $content ? 'folders' : 'finish';

            if ($stage !== 'finish') {
                return $job->advanced(null, $processed, $job->total, [...$report, 'stage' => $stage, 'result' => $result], [...$data, 'stage' => $stage]);
            }
        }

        if ($stage === 'folders') {
            $written = $this->content->folders(self::folderEntries($reader), $actor['id']);
            $result['content'] = ['folders' => ['created' => $written['created'], 'updated' => $written['updated']], 'assets' => [], 'records' => []];
            [$stage, $data] = ['assets', [...$data, 'stage' => 'assets', 'folders' => $written['map'], 'offset' => 0]];
        }

        $failure = null;

        // A page that cannot be written keeps the pages before it: the next run starts again from it.
        while (in_array($stage, ['assets', 'records'], true) && $limits->allows($done)) {
            try {
                [$stage, $data, $result, $read] = $stage === 'assets'
                    ? $this->importAssets($job, $reader, $data, $result, $actor['id'])
                    : $this->importRecords($reader, $data, $result, $actor['id']);
            } catch (OperationConflict|BackupFailed $exception) {
                $failure = $exception->reason;

                break;
            }

            [$processed, $done] = [$processed + $read, $done + max(1, $read)];
        }

        $report = [...$report, 'stage' => $stage, 'result' => $result];

        if ($stage !== 'finish' || $failure !== null) {
            $advanced = $job->advanced(null, $processed, max($job->total, $processed), $report, [...$data, 'stage' => $stage]);

            return $failure === null ? $advanced : $advanced->withError($failure);
        }

        // People and secrets were recorded when the import was confirmed.
        $parts = array_values(array_diff(JobData::texts($data, 'parts'), [PackagePart::People->value, PackagePart::Secrets->value]));

        if ($parts !== []) {
            $this->registry->record($reader->manifest, $parts, $job->id, $this->environment->value, $actor, array_diff_key($result, ['people' => true, 'secrets' => true]), $this->clock->now());
        }

        $this->store->removeWork($job->id);

        return $job->advanced(null, $processed, $processed, [...$report, 'stage' => 'done'], [])->withState(JobState::Done);
    }

    /**
     * Writes the package's project settings, when `$withSettings` (one that
     * carries them without it reports them `settingsSkipped`), and its
     * schema files that are new or differ over `schema/` (those only here
     * are removed, as a pull removes them; those the same are left), and
     * returns the files `added`, `changed`, and `removed`, by path under
     * `schema/`, as the preview lists them. The settings go first: once the
     * files are written, changes are pending and this would refuse to run
     * again. A restore writes them whatever is pending: the package is what
     * the new installation starts from.
     *
     * @return array{files: array{added: list<string>, changed: list<string>, removed: list<string>}, settings: bool, settingsSkipped: bool}
     *
     * @throws PackageRefused `changes_pending`
     */
    private function importProject(PackageReader $reader, string $actorId, bool $restore, bool $withSettings): array
    {
        $settings = $withSettings && $reader->has(ProjectSettingsPart::FILE) ? $reader->json(ProjectSettingsPart::FILE) : null;

        $files = $this->lock->hold(function () use ($reader, $settings, $actorId, $restore): array {
            if (! $restore && $this->changesPending()) {
                throw new PackageRefused('changes_pending');
            }

            if (is_array($settings)) {
                $this->settings->import($settings, ProjectSettingsPart::images($settings, $reader), $actorId);
            }

            $files = $this->schemaFileChanges($reader->manifest);

            foreach ($files['removed'] as $path) {
                @unlink($this->paths->root . '/' . $path);
            }

            foreach ([...$files['added'], ...$files['changed']] as $path) {
                $target = $this->paths->root . '/' . $path;
                $folder = dirname($target);

                if (! is_dir($folder) && ! @mkdir($folder, 0o775, true) && ! is_dir($folder)) {
                    throw new BackupFailed('write_failed', sprintf('Could not create %s.', $folder));
                }

                $partial = $target . '.' . bin2hex(random_bytes(4)) . '.part';
                $reader->extract($path, $partial);

                if (! @rename($partial, $target)) {
                    @unlink($partial);

                    throw new BackupFailed('write_failed', sprintf('Could not write %s.', $path));
                }
            }

            return $files;
        });

        return [
            'files' => array_map(static fn(array $paths): array => array_map(self::relative(...), $paths), $files),
            'settings' => is_array($settings),
            'settingsSkipped' => ! $withSettings && $reader->has(ProjectSettingsPart::FILE),
        ];
    }

    /**
     * Upserts the next page of assets.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $result
     * @return array{string, array<string, mixed>, array<string, mixed>, int}
     *
     * @throws PackageRefused
     * @throws BackupFailed
     */
    private function importAssets(Job $job, PackageReader $reader, array $data, array $result, string $actorId): array
    {
        if (! $reader->has('content/assets.jsonl')) {
            return ['records', [...$data, 'model' => 0, 'offset' => 0], $result, 0];
        }

        $page = $reader->lines('content/assets.jsonl', JobData::int($data, 'offset'), self::PAGE);
        $folders = JobData::textMap($data, 'folders');
        $counts = JobData::counts($result, 'content', 'assets');
        $copy = $this->store->workPath($job->id, 'asset');

        foreach ($page['lines'] as $line) {
            $asset = PackageAsset::read($line['data']) ?? throw new PackageRefused('package_invalid');
            $carried = self::carriedFile($reader, $asset);

            if ($carried !== null) {
                $reader->extract($carried->path, $copy);
            }

            $outcome = $this->content->asset($asset, $carried === null ? null : $copy, $carried?->sha256, $folders, $actorId);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;
            @unlink($copy);
            $data['offset'] = $line['end'];
        }

        $result['content'] = [...JobData::map($result, 'content'), 'assets' => $counts];

        return $page['done'] ? ['records', [...$data, 'model' => 0, 'offset' => 0], $result, count($page['lines'])] : ['assets', $data, $result, count($page['lines'])];
    }

    /**
     * Upserts the next page of records of the current model.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $result
     * @return array{string, array<string, mixed>, array<string, mixed>, int}
     *
     * @throws PackageRefused
     * @throws OperationConflict
     */
    private function importRecords(PackageReader $reader, array $data, array $result, string $actorId): array
    {
        $index = JobData::int($data, 'model');
        $model = $reader->manifest->models[$index] ?? null;

        if ($model === null) {
            return ['finish', $data, $result, 0];
        }

        $page = $reader->lines("content/records/{$model['apiKey']}.jsonl", JobData::int($data, 'offset'), self::PAGE);
        $schema = $this->schema->load();
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, ...JobData::counts($result, 'content', 'records', $model['apiKey'])];

        foreach ($page['lines'] as $line) {
            $record = self::recordOf($line['data'], $model['id']);
            $counts[$this->content->record($record, $schema, $model['fields'], $actorId)]++;
            $data['offset'] = $line['end'];
        }

        $result['content'] = [...JobData::map($result, 'content'), 'records' => [...JobData::map($result, 'content', 'records'), $model['apiKey'] => $counts]];

        return $page['done']
            ? ['records', [...$data, 'model' => $index + 1, 'offset' => 0], $result, count($page['lines'])]
            : ['records', $data, $result, count($page['lines'])];
    }

    /**
     * Whether the inspection offered the project settings: it was started
     * by someone with the project permission.
     */
    private static function offersSettings(Job $job): bool
    {
        return ($job->input['settings'] ?? false) === true;
    }

    /**
     * Whether the job restores a package into an installation being installed from it.
     */
    private static function isRestore(Job $job): bool
    {
        return ($job->input['restore'] ?? false) === true;
    }

    /**
     * A record line of the file of model `$modelId`: one of another model
     * in it is no record this format writes.
     *
     * @throws PackageRefused `package_invalid`
     */
    private static function recordOf(mixed $line, string $modelId): Record
    {
        $record = PackageRecord::read($line);

        return $record !== null && $record->modelId === $modelId ? $record : throw new PackageRefused('package_invalid');
    }

    /**
     * Whether the schema files hold something not applied here: changes,
     * or seeders not run.
     */
    private function changesPending(): bool
    {
        $found = $this->pending->find();

        return ! $found['valid'] || ! $found['inSync'] || $found['seeders'] !== [];
    }

    /**
     * The package's files under `schema/`, by path.
     *
     * @return array<string, ArchivedFile>
     */
    private static function schemaEntries(PackageManifest $manifest): array
    {
        $files = [];

        foreach ($manifest->files as $file) {
            // Only plain paths inside `schema/`: nothing climbs out of it.
            if (str_starts_with($file->path, 'schema/') && ! str_contains($file->path, '..') && ! str_contains($file->path, '\\') && preg_match('#(^|/)\.#', $file->path) !== 1) {
                $files[$file->path] = $file;
            }
        }

        return $files;
    }

    /**
     * The package's schema files that are not here (`added`) or differ from
     * this installation's (`changed`), and this installation's that the
     * package lacks (`removed`), by path; files the same in both are left out.
     *
     * @return array{added: list<string>, changed: list<string>, removed: list<string>}
     */
    private function schemaFileChanges(PackageManifest $manifest): array
    {
        $theirs = self::schemaEntries($manifest);
        $ours = [];

        foreach ((new BackupSources($this->paths))->schema() as $path) {
            $ours[$path] = (string) hash_file('sha256', $this->paths->root . '/' . $path);
        }

        return [
            'added' => array_keys(array_diff_key($theirs, $ours)),
            'changed' => array_keys(array_filter($theirs, static fn(ArchivedFile $file, string $path): bool => isset($ours[$path]) && $ours[$path] !== $file->sha256, ARRAY_FILTER_USE_BOTH)),
            'removed' => array_keys(array_diff_key($ours, $theirs)),
        ];
    }

    /**
     * A path under `schema/` as the preview and the result name it.
     */
    private static function relative(string $path): string
    {
        return substr($path, strlen('schema/'));
    }

    /**
     * The original of `$asset` the package carries, as its manifest lists
     * it, or null when it carries none.
     */
    private static function carriedFile(PackageReader $reader, PackageAsset $asset): ?ArchivedFile
    {
        return $asset->file !== null && $reader->has($asset->file) ? $reader->manifest->file($asset->file) : null;
    }

    /**
     * The package's media folders, as `content/folders.json` lists them.
     *
     * @return list<array<mixed>>
     *
     * @throws PackageRefused
     */
    private static function folderEntries(PackageReader $reader): array
    {
        $folders = $reader->has('content/folders.json') ? $reader->json('content/folders.json') : [];

        return is_array($folders) ? array_values(array_filter($folders, is_array(...))) : [];
    }

    /**
     * The preview's records by model, as `previewStart()` wrote them.
     *
     * @param  array<mixed>  $preview
     * @return list<array{id: string, apiKey: string, label: string|null, records: int, new: int, updated: int, unchanged: int, missing: bool, missingFields: list<string>, invalid: int, replacesSingleton: bool}>
     */
    private static function modelSummaries(array $preview): array
    {
        return array_map(static fn(array $model): array => [
            'id' => JobData::text($model, 'id') ?? '',
            'apiKey' => JobData::text($model, 'apiKey') ?? '',
            'label' => JobData::text($model, 'label'),
            'records' => JobData::int($model, 'records'),
            'new' => JobData::int($model, 'new'),
            'updated' => JobData::int($model, 'updated'),
            'unchanged' => JobData::int($model, 'unchanged'),
            'missing' => ($model['missing'] ?? false) === true,
            'missingFields' => JobData::texts($model, 'missingFields'),
            'invalid' => JobData::int($model, 'invalid'),
            'replacesSingleton' => ($model['replacesSingleton'] ?? false) === true,
        ], JobData::arrays($preview, 'content', 'models'));
    }

    /**
     * The preview's assets.
     *
     * @param  array<mixed>  $preview
     * @return array{total: int, new: int, updated: int, unchanged: int, missingFiles: int}
     */
    private static function assetSummary(array $preview): array
    {
        return [
            'total' => JobData::int($preview, 'content', 'assets', 'total'),
            'new' => JobData::int($preview, 'content', 'assets', 'new'),
            'updated' => JobData::int($preview, 'content', 'assets', 'updated'),
            'unchanged' => JobData::int($preview, 'content', 'assets', 'unchanged'),
            'missingFiles' => JobData::int($preview, 'content', 'assets', 'missingFiles'),
        ];
    }

    /**
     * A job ended by a refused package: `failed`, with the reason and its details.
     */
    private function refused(Job $job, PackageRefused $exception): Job
    {
        return $job
            ->advanced(null, $job->processed, max($job->total, $job->processed), [...$job->report, 'refusal' => (object) $exception->details], $job->data)
            ->withState(JobState::Failed)
            ->withError($exception->reason);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private static function problem(array $report, string $path, string $kind): array
    {
        $count = is_int($report['problemCount'] ?? null) ? $report['problemCount'] : 0;
        $problems = is_array($report['problems'] ?? null) ? $report['problems'] : [];

        if ($count < self::PROBLEMS) {
            $problems[] = ['path' => $path, 'problem' => $kind];
        }

        return [...$report, 'problems' => $problems, 'problemCount' => $count + 1];
    }

    /**
     * @return array{type: string, id: string, name: string}
     */
    private static function actorOf(Job $job): array
    {
        $actor = is_array($job->data['actor'] ?? null) ? $job->data['actor'] : [];
        $text = static fn(string $key): string => is_string($actor[$key] ?? null) ? $actor[$key] : '';

        return ['type' => $text('type') ?: 'user', 'id' => $text('id') ?: $job->createdBy, 'name' => $text('name')];
    }
}
