<?php

declare(strict_types=1);

namespace Croon\Jobs;

use Croon\Auth\Actor;
use Croon\Backups\Backup;
use Croon\Backups\BackupBuilder;
use Croon\Backups\BackupReason;
use Croon\Backups\BackupStore;
use Croon\Backups\BackupVerifier;
use Croon\Config\Environment;
use Croon\Content\Record;
use Croon\Content\RecordRepository;
use Croon\Content\RecordValidity;
use Croon\Content\UniqueValues;
use Croon\Operations\OperationConflict;
use Croon\Operations\ResourceNotFound;
use Croon\Schema\CanonicalJson;
use Croon\Schema\Migrations\MigrationLog;
use Croon\Schema\Migrations\MigrationPlan;
use Croon\Schema\Migrations\MigrationPlanner;
use Croon\Schema\Migrations\MigrationStepKind;
use Croon\Schema\Migrations\PlannedStep;
use Croon\Schema\Migrations\SchemaMigration;
use Croon\Schema\Model;
use Croon\Schema\ModelKind;
use Croon\Schema\PendingChange;
use Croon\Schema\PendingChangeKind;
use Croon\Schema\PendingChanges;
use Croon\Schema\Schema;
use Croon\Schema\SchemaApplications;
use Croon\Schema\SchemaDiff;
use Croon\Schema\SchemaEditor;
use Croon\Schema\SchemaFiles;
use Croon\Schema\SchemaInvalid;
use Croon\Schema\SchemaState;
use Croon\Schema\Seeders\PendingSeeder;
use Croon\Schema\Seeders\PendingSeeders;
use Croon\Schema\Seeders\SeederFiles;
use Croon\Schema\Seeders\SeederLog;
use Croon\Schema\Seeders\SeederRunner;
use Croon\Support\Clock;
use Croon\Support\Timestamp;
use Croon\Validation\ValidationFailed;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Applies the pending changes of the schema files, the ones a person or a
 * deployment reviewed (the files' `hash` in its input), one job per
 * installation. Applying records the files as the applied schema; only the
 * migrations before it rewrite stored values, and the check (`checking`) only
 * reads: batch by batch, it validates the records of the models the changes
 * can make invalid against the files, both versions, as saving and publishing
 * would (`RecordValidity`), and counts those that would need a fix, by model
 * and field; a field made unique is checked for values two records share
 * (`duplicates`), as `fields.update` checks it. Its report (`checked`) lists
 * the changes, those counts, the environment, and whether a backup is
 * required.
 *
 * Outside development, confirming needs a backup (`backup_required`), so what
 * was there before can always be restored; in development it is optional.
 * `backup: true` makes one as part of applying, for whoever may apply
 * (`schema.manage`), without the project permission that managing backups
 * needs: confirming starts a normal backup job (`BackupBuilder`, without the
 * media library, one at a time: `backup_running`), and the first stage of
 * `converting` (`stage: backup`) advances it batch by batch from this job's
 * own runs, so the client drives one job. The backup is listed in Settings ›
 * Backups like any other, as made before applying (`BackupReason`). Once
 * made, it is verified the same way (`BackupVerifier`, `stage: verify`),
 * so the way back is known to be sound before anything changes; while a
 * backup an admin started holds the turn, the apply waits for it. A backup
 * or verification batch that fails ends both jobs `failed` and nothing is
 * applied (`backup_failed`), as does a backup found damaged
 * (`backup_damaged`). A backup's name instead is one an admin finished
 * after the job started. The apply itself (`stage: apply`) is one batch,
 * under the schema lock, in the transaction of `jobs.run`: it checks the
 * files are still the ones reviewed, records them as applied with a history
 * entry (`SchemaApplications`), stores again which records are pending when
 * the languages changed, as changing them in the panel does, and notifies the
 * schema observer (`schema.changed` webhooks). A removed field's values stay
 * in records until each is saved, as deleting a field in the panel leaves
 * them.
 *
 * Changes that need a migration (`PendingChange::$needsMigration`) are
 * applied only when a pending migration in `schema/migrations/` covers them
 * (see `MigrationPlanner`): the migrations run first. The check also checks
 * each pending migration's steps, batch by batch, model by model, as a field
 * conversion checks (records kept, changed, or cleared, unique clashes,
 * broken validations, with the values before and after of the first records
 * a step rewrites or clears: `examples`) or counting the records a step
 * deletes, and validates records with their values as the migrations leave
 * them. Those examples hold stored values, so `jobs.*` show them only to
 * actors who may read the step's model (`JobView`). A unique clash refuses
 * the confirmation, as for conversions. From the confirmation on, the models
 * the migrations rewrite refuse writes (see `ConvertingModels`); a write
 * before it makes the check stale. After the backup, `stage: migrate`
 * runs the migrations in file order, step by step, in batches, rewriting
 * values as conversions do (`RecordConversion`) and deleting records as
 * `records.delete` does (`RecordDeletion`); each migration is recorded as run
 * (`MigrationLog`) in the transaction of the batch that finishes it. Then
 * `stage: apply` applies the files and records the migrations as applied,
 * listed in the history entry. A job that fails midway leaves what ran
 * recorded: the next apply starts from the first migration not recorded, and
 * the backup is the way back.
 *
 * Files or migrations that change, become invalid, or gain a change no
 * migration covers after the check end the job `failed` (or refuse its
 * confirmation), and it is started again on what they hold now.
 *
 * Production seeders this installation has not run (`PendingSeeders`) run
 * last, once the files they need are applied (`stage: seed`): the check
 * pins each one's contents and refuses to start while one has problems
 * (`seeder_invalid`), and each batch creates the next records only if
 * they do not exist (`SeederRunner`), recording each seeder (`SeederLog`)
 * and adding it to the history entry in its transaction. A seeder that
 * cannot run ends the job `failed`, keeping those already run, and the
 * next apply goes on with the rest. With only seeders pending the job
 * still runs, backup included outside development: applying writes the
 * history entry without touching the files.
 */
final readonly class SchemaApplyJob implements JobHandler
{
    public const string KIND = 'schema.apply';

    /** One apply at a time per installation. */
    public const string SUBJECT = 'schema';

    public function __construct(
        private SchemaFiles $files,
        private SchemaState $state,
        private SchemaEditor $editor,
        private PendingChanges $pending,
        private RecordRepository $records,
        private RecordValidity $validity,
        private UniqueValues $unique,
        private JobRepository $jobs,
        private BackupStore $backups,
        private BackupBuilder $builder,
        private BackupVerifier $verifier,
        private SchemaApplications $history,
        private MigrationPlanner $migrations,
        private MigrationLog $log,
        private RecordConversion $conversion,
        private RecordDeletion $deletion,
        private PendingSeeders $seeders,
        private SeederRunner $seeding,
        private SeederLog $seederLog,
        private SeederFiles $seederFiles,
        private Environment $environment,
        private Clock $clock,
    ) {}

    public function kind(): string
    {
        return self::KIND;
    }

    /**
     * Starts the check of applying the files whose hash is `$hash`, with
     * the pending migrations.
     *
     * @throws ValidationFailed `hash` when the files are valid and it is missing or not a SHA-256 hash
     * @throws OperationConflict `files_invalid` (with `schemaErrors` and their `schemaErrorLines`, whatever the hash), `files_changed` (with the files' `hash` now), `nothing_pending`, `migration_mismatch` (with the `migrations` that cannot run here and why), `needs_migration` (with the `changes` no migration covers), `seeder_invalid` (with the `seeders` that cannot run and why), `conversion_active`, or `apply_active`
     */
    public function start(string $hash, Actor $actor): Job
    {
        $found = $this->pending->find();

        if (! $found['valid']) {
            throw new OperationConflict('files_invalid', ['schemaErrors' => (object) $found['errors'], 'schemaErrorLines' => (object) $found['errorLines']]);
        }

        if (preg_match('/^[0-9a-f]{64}$/D', $hash) !== 1) {
            throw new ValidationFailed(['hash' => $hash === '' ? 'required' : 'invalid']);
        }

        if ($found['hash'] !== $hash) {
            throw new OperationConflict('files_changed', ['hash' => $found['hash']]);
        }

        try {
            $files = $this->files->load();
        } catch (SchemaInvalid) {
            throw new OperationConflict('files_invalid');
        }

        if ($files->hash() !== $hash) {
            throw new OperationConflict('files_changed', ['hash' => $files->hash()]);
        }

        $plan = $this->plan($files);
        $seeders = $found['seeders'];

        if ($found['inSync'] && $plan->pending === [] && $plan->waiting === [] && $seeders === []) {
            throw new OperationConflict('nothing_pending');
        }

        self::assertRuns($plan);
        self::assertCovered($found['changes']);
        self::assertSeeders($seeders);
        $this->assertNoConversion();

        $validity = self::modelsToCheck($files, $found['changes'], $found['baseline'] === 'known');
        $migrating = $plan->models();
        $models = array_values(array_unique([...$validity, ...$migrating]));
        $total = array_sum(array_map($this->records->countForModel(...), $models));
        $report = [
            'hash' => $hash,
            'appliedHash' => $found['appliedHash'],
            'environment' => $this->environment->value,
            'backupRequired' => $this->backupRequired(),
            'baseline' => $found['baseline'],
            'changes' => array_map(static fn(PendingChange $change): array => $change->jsonSerialize(), $found['changes']),
            'invalid' => ['count' => 0, 'samples' => [], 'models' => []],
            'duplicates' => $this->duplicates($files, $found['changes']),
            'backup' => null,
            'migrations' => $plan->summaries($files),
            'migrationChecks' => self::emptyChecks($plan),
            'seeders' => array_map(static fn(PendingSeeder $seeder): array => $seeder->jsonSerialize(), $seeders),
        ];
        $job = $this->jobs->create(self::KIND, self::SUBJECT, JobState::Checking, ['hash' => $hash], $total, $actor->id, $report)
            ?? throw new OperationConflict('apply_active');

        return $this->jobs->save($job->advanced(null, 0, $total, $report, [
            'models' => $models,
            'index' => 0,
            'validity' => $validity,
            'migrations' => $plan->pendingIds(),
            'digests' => $plan->digests(),
            'migrationModels' => $migrating,
            'lockedModels' => array_values(array_unique([...$migrating, ...$plan->targets])),
            'seeders' => $this->seederDigests($seeders),
        ]));
    }

    public function run(Job $job, BatchLimits $limits): Job
    {
        return match ($job->state) {
            JobState::Checking => $this->check($job, $limits),
            JobState::Converting => $this->backUp($job) ?? $this->verifyBackup($job) ?? $this->migrate($job, $limits) ?? $this->seed($job, $limits) ?? $this->apply($job),
            default => $job,
        };
    }

    /**
     * Takes `backup`: `true` to make one as part of applying, or the name
     * of a finished backup (`backups.list`) made after the job started;
     * required outside development.
     */
    public function confirm(Job $job, array $options, Actor $actor): Job
    {
        $backup = self::backupOption($options);

        try {
            $files = $this->files->load();
        } catch (SchemaInvalid) {
            throw new OperationConflict('files_invalid');
        }

        if ($files->hash() !== self::hashOf($job)) {
            throw new OperationConflict('files_changed', ['hash' => $files->hash()]);
        }

        $plan = $this->plan($files);

        if (! self::sameMigrations($plan, $job)) {
            throw new OperationConflict('files_changed', ['hash' => $files->hash()]);
        }

        self::assertRuns($plan);
        $found = $this->pending->find();
        self::assertCovered($found['changes']);
        $seeders = $found['seeders'];

        if ($this->seederDigests($seeders) !== self::seedersOf($job)) {
            throw new OperationConflict('files_changed', ['hash' => $files->hash()]);
        }

        self::assertSeeders($seeders);
        $this->assertNoConversion();

        if ($job->stale) {
            throw new OperationConflict('stale_check');
        }

        $checks = is_array($job->report['migrationChecks'] ?? null) ? array_filter($job->report['migrationChecks'], is_string(...), ARRAY_FILTER_USE_KEY) : [];

        foreach (array_keys($checks) as $key) {
            if (JobReport::count($checks, [$key, 'uniqueConflicts']) > 0) {
                throw new OperationConflict('has_duplicates');
            }
        }

        if ($backup === null && $this->backupRequired()) {
            throw new OperationConflict('backup_required');
        }

        if (is_string($backup) && ! $this->madeFor($job, $this->backups->find($backup))) {
            throw new OperationConflict('backup_required');
        }

        $making = $backup === true ? $this->builder->start(false, BackupReason::schemaApply(count($found['changes'])), $actor->id, $this->clock->now()) : null;
        $name = is_string($backup) ? $backup : null;
        $steps = $plan->pendingSteps();
        $migrating = $plan->pending === [] || $plan->skipped ? null : ['processed' => 0, 'total' => array_sum(array_map(fn(PlannedStep $step): int => array_sum(array_map($this->records->countForModel(...), $step->models)), $steps)), 'migration' => null];

        return $job->withState(JobState::Converting, 1)->advanced(null, 0, 1, [
            'backup' => $name,
            'stage' => $making !== null ? 'backup' : ($migrating === null ? 'apply' : 'migrate'),
            'backupProgress' => $making === null ? null : ['processed' => 0, 'total' => 0],
            'migrateProgress' => $migrating,
            'seedProgress' => $seeders === [] ? null : ['processed' => 0, 'total' => count($seeders), 'created' => 0, 'skipped' => 0],
        ] + $job->report, [
            'actor' => ['type' => $actor->type->value, 'id' => $actor->id, 'name' => $actor->name],
            'backup' => $name,
            'backupJob' => $making?->id,
            'migrations' => $plan->pendingIds(),
            'digests' => $plan->digests(),
            'migrationModels' => self::listed($job->data['migrationModels'] ?? null),
            'lockedModels' => self::listed($job->data['lockedModels'] ?? null),
            'done' => [],
            'step' => 0,
            'outcomes' => [],
            'seeders' => self::seedersOf($job),
        ]);
    }

    /**
     * One batch of the backup made as part of applying, while it is not
     * finished; null once it is (or when none is made), and the apply runs.
     */
    private function backUp(Job $job): ?Job
    {
        $id = $job->data['backupJob'] ?? null;

        if (! is_string($id) || is_string($job->data['backup'] ?? null)) {
            return null;
        }

        $backup = $this->jobs->lock($id);

        if ($backup === null || ! $backup->state->runs()) {
            return $backup?->state === JobState::Done ? $this->backedUp($job, $backup) : $job->withState(JobState::Failed)->withError('backup_failed');
        }

        $ran = $this->builder->run($backup, new BatchLimits(seconds: BackupBuilder::BATCH_SECONDS));

        if ($ran->error !== null) {
            // A backup that cannot go on ends: the apply never runs without it.
            $this->jobs->save($ran->withState(JobState::Failed)->withError($ran->error));
            $this->backups->removeWork();

            return $job->withState(JobState::Failed)->withError('backup_failed');
        }

        $ran = $this->jobs->save($ran);
        $progress = ['processed' => $ran->processed, 'total' => max($ran->total, $ran->processed)];

        return $ran->state === JobState::Done
            ? $this->backedUp($job, $ran)
            : $job->advanced(null, 0, 1, ['backupProgress' => $progress] + $job->report, $job->data);
    }

    /**
     * The job once its backup is finished, ready for the backup's
     * verification (`stage: verify`) in its next batch.
     */
    private function backedUp(Job $job, Job $backup): Job
    {
        $file = is_string($backup->report['file'] ?? null) ? $backup->report['file'] : null;

        if ($file === null) {
            return $job->withState(JobState::Failed)->withError('backup_failed');
        }

        $report = [
            'backup' => $file,
            'stage' => 'verify',
            'backupProgress' => ['processed' => $backup->processed, 'total' => max($backup->total, $backup->processed)],
            'verifyProgress' => ['processed' => 0, 'total' => 0],
        ] + $job->report;

        return $job->advanced(null, 0, 1, $report, ['backup' => $file, 'verifyJob' => null] + $job->data);
    }

    /**
     * One batch of the verification of the backup made as part of
     * applying, while `stage` is `verify`; null otherwise. The first batch
     * starts the verification job; while a backup an admin started holds
     * the turn (`backup_running`), each batch tries again, so the apply
     * waits for it and never goes on with the backup unverified. A backup
     * no longer there, a verification that cannot go on, or one cancelled
     * from Settings › Backups ends the apply `failed` (`backup_failed`),
     * and a backup found damaged ends it `backup_damaged`: nothing is
     * applied without a sound way back.
     */
    private function verifyBackup(Job $job): ?Job
    {
        if (($job->report['stage'] ?? null) !== 'verify') {
            return null;
        }

        $id = $job->data['verifyJob'] ?? null;

        if (! is_string($id)) {
            return $this->startVerification($job);
        }

        $verification = $this->jobs->lock($id);

        if ($verification === null || ! $verification->state->runs()) {
            return $verification?->state === JobState::Done ? $this->verified($job, $verification) : $job->withState(JobState::Failed)->withError('backup_failed');
        }

        $ran = $this->verifier->run($verification, new BatchLimits(seconds: BackupBuilder::BATCH_SECONDS));

        if ($ran->error !== null) {
            // A verification that cannot go on ends: the apply never runs on an unknown backup.
            $this->jobs->save($ran->withState(JobState::Failed)->withError($ran->error));

            return $job->withState(JobState::Failed)->withError('backup_failed');
        }

        $ran = $this->jobs->save($ran);
        $progress = ['processed' => $ran->processed, 'total' => max($ran->total, $ran->processed)];

        return $ran->state === JobState::Done
            ? $this->verified($job, $ran)
            : $job->advanced(null, 0, 1, ['verifyProgress' => $progress] + $job->report, $job->data);
    }

    /**
     * Starts verifying the backup made as part of applying, or waits a
     * batch while another backup job holds the turn.
     */
    private function startVerification(Job $job): Job
    {
        $file = is_string($job->data['backup'] ?? null) ? $job->data['backup'] : '';

        try {
            $verification = $this->verifier->start($file, self::actorOf($job)['id']);
        } catch (ResourceNotFound) {
            return $job->withState(JobState::Failed)->withError('backup_failed');
        } catch (OperationConflict $conflict) {
            return $conflict->reason === 'backup_running'
                ? $job->advanced(null, 0, 1, $job->report, $job->data)
                : $job->withState(JobState::Failed)->withError('backup_failed');
        }

        return $job->advanced(null, 0, 1, $job->report, ['verifyJob' => $verification->id] + $job->data);
    }

    /**
     * The job once its backup's verification is done: ready for the
     * migrations or the apply when the backup is sound.
     */
    private function verified(Job $job, Job $verification): Job
    {
        if (($verification->report['valid'] ?? null) !== true) {
            return $job->withState(JobState::Failed)->withError('backup_damaged');
        }

        $report = ['stage' => self::afterBackup($job), 'verifyProgress' => ['processed' => $verification->total, 'total' => $verification->total]] + $job->report;

        return $job->advanced(null, 0, 1, $report, $job->data);
    }

    /**
     * The stage after the backup: the migrations when any run, else the apply.
     */
    private static function afterBackup(Job $job): string
    {
        return is_array($job->report['migrateProgress'] ?? null) ? 'migrate' : 'apply';
    }

    /**
     * One batch of the check: the records of each model to check, in
     * model order and then record ID order, through the pending migration
     * steps of their model and then validated against the files.
     */
    private function check(Job $job, BatchLimits $limits): Job
    {
        try {
            $files = $this->files->load();
        } catch (SchemaInvalid) {
            return $job->withState(JobState::Failed)->withError('files_invalid');
        }

        if ($files->hash() !== self::hashOf($job)) {
            return $job->withState(JobState::Failed)->withError('files_changed');
        }

        $plan = $this->plan($files);

        if (! self::sameMigrations($plan, $job)) {
            return $job->withState(JobState::Failed)->withError('files_changed');
        }

        if ($plan->blocked() !== []) {
            return $job->withState(JobState::Failed)->withError('migration_mismatch');
        }

        $models = self::listed($job->data['models'] ?? null);
        $validity = self::listed($job->data['validity'] ?? null);
        $index = is_int($job->data['index'] ?? null) ? $job->data['index'] : 0;
        $checkpoint = $job->checkpoint;
        $report = $job->report;
        $processed = 0;

        while ($index < count($models)) {
            $model = in_array($models[$index], $validity, true) ? $files->model($models[$index]) : null;
            $steps = $plan->pendingSteps($models[$index]);

            // A model removed from the files meanwhile fails the hash check above.
            if ($model === null && $steps === []) {
                $index++;
                $checkpoint = null;

                continue;
            }

            $batch = $this->records->batch($models[$index], $checkpoint, $limits->records);

            foreach ($batch as $record) {
                if (! $limits->allows($processed)) {
                    return $job->advanced($checkpoint, $job->processed + $processed, $job->total, $report, ['index' => $index] + $job->data);
                }

                $report = $this->checkRecord($job, $report, $record, $model, $files, $steps);
                $checkpoint = $record->id;
                $processed++;
            }

            // A full batch may have more records after it.
            if (count($batch) === $limits->records) {
                continue;
            }

            $index++;
            $checkpoint = null;
        }

        $checked = $job->processed + $processed;

        return $job->advanced(null, $checked, $checked, $report, ['index' => $index] + $job->data)->withState(JobState::Checked);
    }

    /**
     * One batch of the migrations, while the stage is `migrate`; null
     * otherwise. A batch works on one step: it rewrites or deletes the next
     * records of its model; the batch that finds none left moves to the
     * next step, and after the last step of a migration records it as run.
     */
    private function migrate(Job $job, BatchLimits $limits): ?Job
    {
        if (($job->report['stage'] ?? null) !== 'migrate') {
            return null;
        }

        try {
            $files = $this->files->load();
        } catch (SchemaInvalid) {
            return $job->withState(JobState::Failed)->withError('files_invalid');
        }

        $plan = $this->plan($files);
        $done = self::listed($job->data['done'] ?? null);

        if ($plan->errors !== []) {
            return $job->withState(JobState::Failed)->withError('files_invalid');
        }

        if ($files->hash() !== self::hashOf($job) || ! self::sameMigrations($plan, $job, $done)) {
            return $job->withState(JobState::Failed)->withError('files_changed');
        }

        $migration = $plan->pending[0] ?? null;

        if ($migration === null) {
            return $job->advanced(null, 0, 1, ['stage' => 'apply'] + $job->report, $job->data);
        }

        if ($plan->blocked() !== []) {
            return $job->withState(JobState::Failed)->withError('migration_mismatch');
        }

        $index = is_int($job->data['step'] ?? null) ? $job->data['step'] : 0;
        $planned = $plan->step($migration->id, $index);

        // A step on what this installation never applied has nothing to run.
        if ($planned === null) {
            return $this->stepDone($job, $migration, $index, $job->report, $job->data, $plan->migrationModels($migration->id));
        }

        $model = is_int($job->data['stepModel'] ?? null) ? $job->data['stepModel'] : 0;
        [$model, $checkpoint, $processed, $finished, $outcomes] = $this->runStep($planned, $model, $job->checkpoint, $limits, is_array($job->data['outcomes'] ?? null) ? $job->data['outcomes'] : []);
        $progress = is_array($job->report['migrateProgress'] ?? null) ? $job->report['migrateProgress'] : [];
        $report = ['migrateProgress' => [
            'processed' => (is_int($progress['processed'] ?? null) ? $progress['processed'] : 0) + $processed,
            'total' => is_int($progress['total'] ?? null) ? $progress['total'] : 0,
            'migration' => $migration->id,
        ]] + $job->report;
        $data = ['outcomes' => $outcomes, 'stepModel' => $model] + $job->data;

        if (! $finished) {
            return $job->advanced($checkpoint, 0, 1, $report, $data);
        }

        return $this->stepDone($job, $migration, $planned->index, $report, $data, $plan->migrationModels($migration->id));
    }

    /**
     * The job once step `$index` of `$migration` is finished: on to the
     * next step, or, after the last one, the migration recorded as run,
     * with `$models`, those whose records it changed.
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $data
     * @param  list<string>  $models
     */
    private function stepDone(Job $job, SchemaMigration $migration, int $index, array $report, array $data, array $models): Job
    {
        if ($index < count($migration->steps) - 1) {
            return $job->advanced(null, 0, 1, $report, ['step' => $index + 1, 'stepModel' => 0] + $data);
        }

        $outcomes = is_array($data['outcomes'] ?? null) ? $data['outcomes'] : [];
        $this->log->record($migration, $job->id, $this->environment->value, self::actorOf($job), [
            'origin' => 'run',
            'steps' => array_map(static fn(int $step): mixed => $outcomes["{$migration->id}:{$step}"] ?? (object) [], array_keys($migration->steps)),
        ], $this->clock->now(), applied: false, models: $models);

        return $job->advanced(null, 0, 1, $report, ['step' => 0, 'stepModel' => 0, 'done' => [...self::listed($data['done'] ?? null), $migration->id]] + $data);
    }

    /**
     * Runs one batch of a step: deletes the next records of its model, or
     * rewrites the next ones after `$checkpoint` in model `$model` of those
     * it goes through (an index of `models`), moving on to the next model
     * when that one has none left, and counts what happened to each under
     * the step's key of `$outcomes`.
     *
     * @param  array<mixed>  $outcomes
     * @return array{0: int, 1: string|null, 2: int, 3: bool, 4: array<mixed>} the model, the checkpoint, how many records, whether the step is finished, and the outcomes
     */
    private function runStep(PlannedStep $planned, int $model, ?string $checkpoint, BatchLimits $limits, array $outcomes): array
    {
        $key = $planned->key();
        $counts = is_array($outcomes[$key] ?? null) ? array_filter($outcomes[$key], is_string(...), ARRAY_FILTER_USE_KEY) : [];

        if ($planned->plan === null) {
            $deleted = $this->deletion->next($planned->model, $limits);
            $outcomes[$key] = ['deleted' => JobReport::count($counts, ['deleted']) + $deleted];

            return [$model, null, $deleted, $deleted === 0, $outcomes];
        }

        $models = $planned->models;
        $batch = [];

        while ($model < count($models)) {
            $batch = $this->records->batch($models[$model], $checkpoint, $limits->records);

            if ($batch !== []) {
                break;
            }

            $model++;
            $checkpoint = null;
        }

        $after = $planned->schema->withModel($planned->plan->model);
        $processed = 0;

        foreach ($batch as $record) {
            if (! $limits->allows($processed)) {
                break;
            }

            [$draft, $published] = $this->conversion->convert($record, $planned->schema, $planned->plan);
            $this->conversion->rewrite($record, $after, $planned->plan, $draft, $published);
            $outcome = RecordConversion::worst($draft, $published);

            if ($outcome !== null) {
                $counts = JobReport::increment($counts, [$outcome->value]);
            }

            $checkpoint = $record->id;
            $processed++;
        }

        $outcomes[$key] = ['kept' => 0, 'changed' => 0, 'cleared' => 0, ...$counts];
        $finished = $model >= count($models) || ($model === count($models) - 1 && $processed === count($batch) && count($batch) < $limits->records);

        return [$model, $checkpoint, $processed, $finished, $outcomes];
    }

    /**
     * Applies the files, if they are still the ones checked and every
     * change that needs a migration is covered by one that ran; otherwise
     * the job fails with the reason. The migrations it ran (or that an
     * earlier apply ran) are recorded as applied and listed in the history;
     * an installation that applied nothing yet records the pending ones as
     * skipped, since it has no content to migrate.
     */
    private function apply(Job $job): Job
    {
        $actor = $job->data['actor'] ?? null;
        $backup = is_string($job->data['backup'] ?? null) ? $job->data['backup'] : null;
        $invalid = $job->report['invalid'] ?? null;
        $invalidCount = is_array($invalid) && is_int($invalid['count'] ?? null) ? $invalid['count'] : 0;

        if (! is_array($actor) || ! is_string($actor['type'] ?? null) || ! is_string($actor['id'] ?? null) || ! is_string($actor['name'] ?? null)) {
            return $job->withState(JobState::Failed)->withError('not_confirmed');
        }

        $by = ['type' => $actor['type'], 'id' => $actor['id'], 'name' => $actor['name']];
        $next = is_array($job->report['seedProgress'] ?? null) ? 'seed' : 'done';

        try {
            $files = $this->files->load();
        } catch (SchemaInvalid) {
            return $job->withState(JobState::Failed)->withError('files_invalid');
        }

        if ($files->hash() !== self::hashOf($job)) {
            return $job->withState(JobState::Failed)->withError('files_changed');
        }

        $plan = $this->plan($files);

        // Only seeders are pending: the files stay as applied, and the entry says so.
        if ($this->state->inSync($files) && $plan->pending === [] && $plan->waiting === []) {
            $applied = $this->state->appliedHash();
            $this->history->record($job->id, $this->environment->value, $by, $applied, $files->hash(), [], 'known', $backup, $invalidCount, $this->clock->now());

            return $this->applied($job, $next);
        }

        try {
            $this->editor->applyPending(self::hashOf($job), function (?Schema $applied, Schema $files, ?string $from) use ($job, $by, $backup, $invalidCount): void {
                $plan = $this->migrations->plan($applied, $files, $from === null);

                // Migrations that appeared after the last migrate batch have not run.
                if (! $plan->skipped && $plan->pending !== []) {
                    throw new OperationConflict('files_changed');
                }

                self::assertRuns($plan);
                $changes = $applied === null ? [] : $plan->cover($this->pending->withRecords(SchemaDiff::compare($applied, $files)));
                self::assertCovered($changes);
                $now = $this->clock->now();
                $migrations = $plan->skipped ? $plan->pending : $plan->waiting;
                $steps = array_column($plan->summaries($files), 'steps', 'id');

                foreach ($plan->skipped ? $plan->pending : [] as $migration) {
                    $this->log->record($migration, $job->id, $this->environment->value, $by, ['origin' => 'skipped'], $now, applied: true);
                }

                // Whether a record is pending depends on the languages (see `UpdateLocales`).
                if ($applied === null || CanonicalJson::encode($applied->locales) !== CanonicalJson::encode($files->locales)) {
                    $this->records->refreshPending($files);
                }

                $this->history->record(
                    $job->id,
                    $this->environment->value,
                    $by,
                    $from,
                    $files->hash(),
                    array_map(static fn(PendingChange $change): array => $change->jsonSerialize(), $changes),
                    $applied === null ? 'unknown' : 'known',
                    $backup,
                    $invalidCount,
                    $now,
                    array_map(static fn(SchemaMigration $migration): array => [
                        'id' => $migration->id,
                        'file' => $migration->file,
                        'description' => $migration->description,
                        'steps' => $steps[$migration->id] ?? [],
                        'skipped' => $plan->skipped,
                        'outcomes' => $plan->skipped ? self::noOutcomes($steps[$migration->id] ?? []) : self::outcomesOf($job->data, $migration->id, $steps[$migration->id] ?? []),
                    ], $migrations),
                );
                $this->log->markApplied($plan->waitingIds(), $now);
            });
        } catch (OperationConflict $exception) {
            return $job->withState(JobState::Failed)->withError($exception->reason);
        } catch (SchemaInvalid) {
            return $job->withState(JobState::Failed)->withError('files_invalid');
        }

        return $this->applied($job, $next);
    }

    /**
     * What each of a migration's steps did to records in this job, as the
     * history keeps it, aligned with `$steps`: `{kept, changed, cleared}`
     * or `{deleted}` counts, null for a step this job did not run.
     *
     * @param  array<string, mixed>  $data  the job's data
     * @return list<array<string, int>|null>
     */
    private static function outcomesOf(array $data, string $id, mixed $steps): array
    {
        $outcomes = is_array($data['outcomes'] ?? null) ? $data['outcomes'] : [];

        return array_map(static function (int $step) use ($outcomes, $id): ?array {
            $counts = $outcomes["{$id}:{$step}"] ?? null;

            if (! is_array($counts)) {
                return null;
            }

            $count = static fn(string $key): int => is_int($counts[$key] ?? null) ? $counts[$key] : 0;

            return array_key_exists('deleted', $counts)
                ? ['deleted' => $count('deleted')]
                : ['kept' => $count('kept'), 'changed' => $count('changed'), 'cleared' => $count('cleared')];
        }, is_array($steps) ? array_keys($steps) : []);
    }

    /**
     * A step that no job counted has no outcome.
     *
     * @return list<null>
     */
    private static function noOutcomes(mixed $steps): array
    {
        return array_map(static fn(): null => null, is_array($steps) ? array_values($steps) : []);
    }

    /**
     * The job once the files are applied: on to the seeders, or done.
     */
    private function applied(Job $job, string $next): Job
    {
        $advanced = $job->advanced(null, 1, 1, ['stage' => $next] + $job->report, $job->data);

        return $next === 'done' ? $advanced->withState(JobState::Done) : $advanced;
    }

    /**
     * One batch of the seeders, while the stage is `seed`; null otherwise.
     * It runs the next seeders the check pinned, in order, if their files
     * are still the ones checked: each creates its record or is skipped,
     * and is recorded with the history entry in this batch's transaction.
     * A seeder that cannot run fails the job, keeping those run before it;
     * the next apply goes on with the rest.
     */
    private function seed(Job $job, BatchLimits $limits): ?Job
    {
        if (($job->report['stage'] ?? null) !== 'seed') {
            return null;
        }

        try {
            $files = $this->files->load();
        } catch (SchemaInvalid) {
            return $job->withState(JobState::Failed)->withError('files_invalid');
        }

        if ($files->hash() !== self::hashOf($job)) {
            return $job->withState(JobState::Failed)->withError('files_changed');
        }

        $pinned = self::seedersOf($job);
        $recorded = $this->seederLog->recorded(array_keys($pinned));
        $actor = self::actorOf($job);
        $progress = is_array($job->report['seedProgress'] ?? null) ? $job->report['seedProgress'] : [];
        $counts = [SeederLog::CREATED => 0, SeederLog::SKIPPED => 0];
        $ran = [];
        $error = null;
        $finished = true;

        // Only the files of the seeders this batch runs are read again.
        foreach ($pinned as $id => ['file' => $file, 'digest' => $digest]) {
            if (isset($recorded[$id])) {
                continue;
            }

            if (! $limits->allows(count($ran))) {
                $finished = false;

                break;
            }

            $seeder = $this->seederFiles->digest($file) === $digest ? $this->seeders->one($file, $files) : null;

            if ($seeder === null) {
                $error = 'files_changed';

                break;
            }

            try {
                $outcome = $seeder->problems === [] ? $this->seeding->run($seeder, $files, $actor['id']) : throw new OperationConflict('seeder_invalid');
            } catch (OperationConflict $exception) {
                $error = $exception->reason;

                break;
            }

            $this->seederLog->record($seeder->seeder, $outcome, $job->id, $this->environment->value, $actor, $this->clock->now());
            $counts[$outcome]++;
            $ran[] = ['id' => $id, 'file' => $seeder->seeder->file, 'model' => $seeder->model?->apiKey, 'title' => $seeder->title, 'outcome' => $outcome];
        }

        $this->history->addSeeders($job->id, $ran);
        $number = static fn(string $key): int => is_int($progress[$key] ?? null) ? $progress[$key] : 0;
        $report = ['seedProgress' => [
            'processed' => $number('processed') + count($ran),
            'total' => $number('total'),
            'created' => $number(SeederLog::CREATED) + $counts[SeederLog::CREATED],
            'skipped' => $number(SeederLog::SKIPPED) + $counts[SeederLog::SKIPPED],
        ]] + $job->report;

        if ($error !== null) {
            return $job->advanced(null, 0, 1, $report, $job->data)->withState(JobState::Failed)->withError($error);
        }

        return $finished
            ? $job->advanced(null, 1, 1, ['stage' => 'done'] + $report, $job->data)->withState(JobState::Done)
            : $job->advanced(null, 0, 1, $report, $job->data);
    }

    /**
     * Checks a record: through each pending migration step of its model,
     * in order, as each would convert or delete it, and then, with the
     * values the steps leave, against the files when its model is
     * validated (`$model`).
     *
     * @param  array<string, mixed>  $report
     * @param  list<PlannedStep>  $steps
     * @return array<string, mixed>
     */
    private function checkRecord(Job $job, array $report, Record $record, ?Model $model, Schema $files, array $steps): array
    {
        foreach ($steps as $planned) {
            if ($planned->plan === null) {
                return JobReport::sample($report, ['migrationChecks', $planned->key(), 'deleted'], $record->id);
            }

            [$draft, $published] = $this->conversion->convert($record, $planned->schema, $planned->plan);
            $report = $this->conversion->check($job->id, $planned->key() . "\0", $planned->plan, $report, ['migrationChecks', $planned->key()], $record->id, $draft, $published);
            $report = RecordConversion::example($report, ['migrationChecks', $planned->key()], $record, $draft, $published);
            $record = RecordConversion::converted($record, $draft, $published);
        }

        return $model === null ? $report : $this->checkValidity($report, $record, $model, $files);
    }

    /**
     * Counts a record that would be refused under the files: in all, in its
     * model, and in each field it fails.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function checkValidity(array $report, Record $record, Model $model, Schema $files): array
    {
        $errors = $this->validity->errors($record, $model, $files);

        if ($errors === []) {
            return $report;
        }

        $invalid = is_array($report['invalid'] ?? null) ? $report['invalid'] : [];
        $samples = is_array($invalid['samples'] ?? null) ? array_values(array_filter($invalid['samples'], is_string(...))) : [];
        $models = is_array($invalid['models'] ?? null) ? array_values(array_filter($invalid['models'], is_array(...))) : [];
        $last = count($models) - 1;

        if ($last < 0 || ($models[$last]['id'] ?? null) !== $model->id) {
            $models[] = ['id' => $model->id, 'apiKey' => $model->apiKey, 'label' => $model->label, 'count' => 0, 'fields' => []];
            $last++;
        }

        $fields = is_array($models[$last]['fields'] ?? null) ? $models[$last]['fields'] : [];

        foreach (array_unique(array_map(static fn(string $key): string => explode('.', $key)[0], array_keys($errors))) as $apiKey) {
            $fields[$apiKey] = (is_int($fields[$apiKey] ?? null) ? $fields[$apiKey] : 0) + 1;
        }

        $models[$last]['count'] = (is_int($models[$last]['count'] ?? null) ? $models[$last]['count'] : 0) + 1;
        $models[$last]['fields'] = $fields;

        if (count($samples) < JobReport::SAMPLES) {
            $samples[] = $record->id;
        }

        $report['invalid'] = [
            'count' => (is_int($invalid['count'] ?? null) ? $invalid['count'] : 0) + 1,
            'samples' => $samples,
            'models' => $models,
        ];

        return $report;
    }

    /**
     * The fields whose validations changed to unique while two records of
     * their model share a value.
     *
     * @param  list<PendingChange>  $changes
     * @return list<array{modelId: string, model: string, field: string}>
     */
    private function duplicates(Schema $files, array $changes): array
    {
        $found = [];

        foreach ($changes as $change) {
            $model = $change->model === null ? null : $files->model($change->model->id);
            $field = $change->field === null ? null : $model?->field($change->field->id);

            if ($model === null || $field === null || ! $field->hasValidation('unique') || ! in_array($change->kind, [PendingChangeKind::FieldChanged, PendingChangeKind::FieldAdded], true)) {
                continue;
            }

            if (($change->details[0]['property'] ?? 'validations') === 'validations' && $this->unique->hasDuplicates($model, $field)) {
                $found[] = ['modelId' => $model->id, 'model' => $model->label, 'field' => $field->apiKey];
            }
        }

        return $found;
    }

    /**
     * The models whose records the changes can make invalid, in the files'
     * order: those with a changed or added field or changed properties;
     * every collection and singleton when the languages or a block
     * changed (blocks are inside their records), or when what was applied
     * is not known.
     *
     * @param  list<PendingChange>  $changes
     * @return list<string>
     */
    private static function modelsToCheck(Schema $files, array $changes, bool $known): array
    {
        $all = ! $known;
        $ids = [];

        foreach ($changes as $change) {
            if (str_starts_with($change->kind->value, 'locale')) {
                $all = true;
            }

            if ($change->model === null || ! in_array($change->kind, [PendingChangeKind::ModelChanged, PendingChangeKind::FieldAdded, PendingChangeKind::FieldChanged], true)) {
                continue;
            }

            if ($change->model->kind === ModelKind::Block) {
                $all = true;
            }

            $ids[$change->model->id] = true;
        }

        $models = array_filter($files->orderedModels(), static fn(Model $model): bool => $model->kind !== ModelKind::Block && ($all || isset($ids[$model->id])));

        return array_values(array_map(static fn(Model $model): string => $model->id, $models));
    }

    /**
     * @param  list<PendingChange>  $changes
     *
     * @throws OperationConflict `needs_migration`, with the changes that need one no migration covers
     */
    private static function assertCovered(array $changes): void
    {
        $blocked = array_values(array_filter($changes, static fn(PendingChange $change): bool => $change->blocksApply()));

        if ($blocked !== []) {
            throw new OperationConflict('needs_migration', ['changes' => $blocked]);
        }
    }

    /**
     * @param  list<PendingSeeder>  $seeders
     *
     * @throws OperationConflict `seeder_invalid`, with the seeders that cannot run and why
     */
    private static function assertSeeders(array $seeders): void
    {
        $blocked = array_values(array_filter($seeders, static fn(PendingSeeder $seeder): bool => $seeder->problems !== []));

        if ($blocked !== []) {
            throw new OperationConflict('seeder_invalid', ['seeders' => $blocked]);
        }
    }

    /**
     * The pending seeders' files and a digest of their contents, in the
     * order they run, by ID: the check pins them, so the job runs only
     * what was checked, reading each file again only when it runs it.
     *
     * @param  list<PendingSeeder>  $seeders
     * @return array<string, array{file: string, digest: string}>
     */
    private function seederDigests(array $seeders): array
    {
        $digests = [];

        foreach ($seeders as $seeder) {
            $digests[$seeder->seeder->id] = ['file' => $seeder->seeder->file, 'digest' => $this->seederFiles->digest($seeder->seeder->file)];
        }

        return $digests;
    }

    /**
     * The seeders the check pinned, in the order they run.
     *
     * @return array<string, array{file: string, digest: string}>
     */
    private static function seedersOf(Job $job): array
    {
        $seeders = $job->data['seeders'] ?? null;
        $pinned = [];

        foreach (is_array($seeders) ? $seeders : [] as $id => $seeder) {
            if (is_string($id) && is_array($seeder) && is_string($seeder['file'] ?? null) && is_string($seeder['digest'] ?? null)) {
                $pinned[$id] = ['file' => $seeder['file'], 'digest' => $seeder['digest']];
            }
        }

        return $pinned;
    }

    /**
     * @throws OperationConflict `files_invalid` for migration files that do not read, `migration_mismatch` with the `migrations` that cannot run here
     */
    private static function assertRuns(MigrationPlan $plan): void
    {
        if ($plan->errors !== []) {
            throw new OperationConflict('files_invalid', ['schemaErrors' => (object) $plan->errors]);
        }

        if ($plan->blocked() !== []) {
            throw new OperationConflict('migration_mismatch', ['migrations' => $plan->blocked()]);
        }
    }

    /**
     * The migrations as they would run now on the applied schema.
     */
    private function plan(Schema $files): MigrationPlan
    {
        $fresh = $this->state->appliedHash() === null;

        return $this->migrations->plan($fresh ? new Schema(locales: $files->locales) : $this->files->applied($this->state), $files, $fresh);
    }

    /**
     * The report of each pending step before the check reads a record:
     * what a conversion counts, or the records a deletion removes.
     *
     * @return array<string, mixed>
     */
    private static function emptyChecks(MigrationPlan $plan): array
    {
        $checks = [];

        foreach ($plan->pendingSteps() as $step) {
            $checks[$step->key()] = $step->step->kind === MigrationStepKind::DeleteModel ? ['deleted' => JobReport::tally()] : RecordConversion::emptyCheck();
        }

        return $checks;
    }

    /**
     * Who confirmed the apply, as the operation log names them.
     *
     * @return array{type: string, id: string, name: string}
     */
    private static function actorOf(Job $job): array
    {
        $actor = $job->data['actor'] ?? null;

        return is_array($actor) && is_string($actor['type'] ?? null) && is_string($actor['id'] ?? null) && is_string($actor['name'] ?? null)
            ? ['type' => $actor['type'], 'id' => $actor['id'], 'name' => $actor['name']]
            : ['type' => 'user', 'id' => $job->createdBy, 'name' => ''];
    }

    /**
     * Whether the pending migrations are still the ones the check read,
     * file for file and content for content, but for those the job ran
     * since (`$done`).
     *
     * @param  list<string>  $done
     */
    private static function sameMigrations(MigrationPlan $plan, Job $job, array $done = []): bool
    {
        $checked = is_array($job->data['digests'] ?? null) ? array_diff_key($job->data['digests'], array_flip($done)) : [];
        $now = $plan->digests();
        ksort($checked);
        ksort($now);

        return $plan->pendingIds() === array_values(array_diff(self::listed($job->data['migrations'] ?? null), $done)) && $now === $checked;
    }

    /**
     * @return list<string>
     */
    private static function listed(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * Conversions rewrite records against the files, and deleting a model
     * changes them, so neither runs at once with an apply.
     *
     * @throws OperationConflict `conversion_active`
     */
    private function assertNoConversion(): void
    {
        if ($this->jobs->inStates(JobState::active(), [FieldConversionJob::KIND, ModelDeletionJob::KIND]) !== []) {
            throw new OperationConflict('conversion_active');
        }
    }

    private function backupRequired(): bool
    {
        return $this->environment !== Environment::Development;
    }

    /**
     * Whether `$backup` is a finished backup, not found damaged, made after
     * the job started: one made for this apply.
     */
    private function madeFor(Job $job, ?Backup $backup): bool
    {
        if ($backup === null || $backup->valid === false) {
            return false;
        }

        $made = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $backup->createdAt, new DateTimeZone('UTC'));

        return $made !== false && $made >= Timestamp::parse($job->createdAt);
    }

    /**
     * `true` to make a backup, a backup's name, or null for none.
     *
     * @param  array<mixed>  $options
     *
     * @throws ValidationFailed
     */
    private static function backupOption(array $options): string|true|null
    {
        $errors = [];

        foreach (array_keys($options) as $key) {
            if ($key !== 'backup') {
                $errors[(string) $key] = 'unknown';
            }
        }

        $backup = $options['backup'] ?? null;

        if ($backup !== null && $backup !== true && $backup !== false && (! is_string($backup) || ! BackupStore::isName($backup))) {
            $errors['backup'] = 'invalid';
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }

        return $backup === true || is_string($backup) ? $backup : null;
    }

    private static function hashOf(Job $job): string
    {
        return is_string($job->input['hash'] ?? null) ? $job->input['hash'] : '';
    }
}
