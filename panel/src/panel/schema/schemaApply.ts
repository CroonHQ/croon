import { VALUE_OUTCOMES, type RunnableJob, type Tally, type ValueOutcome } from './conversion'
import {
  changeRows,
  describeMigrationStep,
  rowTag,
  type JoinList,
  type MigrationStepSummary,
  type PendingMigration,
  type PendingSeeder,
  type SchemaChange,
  type SchemaChangeKind,
  type SchemaChanges,
  type Translate,
} from './schemaChanges'
import type { SchemaStatus } from './types'

export type Environment = SchemaStatus['environment']

/** Records of one model the changes would leave invalid, by field API name. */
export interface ApplyInvalidModel {
  id: string
  apiKey: string
  label: string
  count: number
  fields: Record<string, number>
}

/**
 * What the check found for one step of a pending migration: what a field
 * conversion counts, or the records a deletion removes.
 */
export interface MigrationCheck {
  records?: Record<ValueOutcome, Tally>
  uniqueConflicts?: Tally
  invalid?: Tally
  deleted?: Tally
  /** The draft value before and after of the first records the step rewrites or clears, shortened. */
  examples?: MigrationExample[]
}

/** A record's value before and after a migration step, as the check found it. */
export interface MigrationExample {
  id: string
  from: unknown
  to: unknown
}

/** What the check of applying the changes found (`schema.apply`'s job report). */
export interface ApplyReport {
  hash: string
  appliedHash: string | null
  environment: Environment
  /** Whether confirming needs a backup made after the job started. */
  backupRequired: boolean
  baseline: 'known' | 'unknown'
  changes: SchemaChange[]
  invalid: { count: number; samples: string[]; models: ApplyInvalidModel[] }
  /** Fields made unique while two records of their model share a value. */
  duplicates: { modelId: string; model: string; field: string }[]
  /** The backup named when it was confirmed, or made as part of applying once finished. */
  backup: string | null
  /** The migrations that run before the files are applied, and those an earlier apply ran. */
  migrations?: PendingMigration[]
  /** What the check found for each step to run, by `{migration ID}:{step index}`. */
  migrationChecks?: Record<string, MigrationCheck> | []
  /** The production seeders that run once the files are applied. */
  seeders?: PendingSeeder[]
  /** Once confirmed: making the backup and verifying it (when one is made), running the migrations (when any), applying, then the seeders (when any). */
  stage?: 'backup' | 'verify' | 'migrate' | 'apply' | 'seed' | 'done'
  /** The backup made as part of applying, while it is made. */
  backupProgress?: { processed: number; total: number } | null
  /** The files of that backup verified, once it is made. */
  verifyProgress?: { processed: number; total: number } | null
  /** The records the migrations rewrite or delete, and the migration running. */
  migrateProgress?: { processed: number; total: number; migration: string | null } | null
  /** The seeders run, those that created their record, and those skipped because it was there. */
  seedProgress?: { processed: number; total: number; created: number; skipped: number } | null
}

/** A job that applies the pending schema changes. */
export interface ApplyJob extends RunnableJob {
  kind: 'schema.apply'
  input: { hash: string }
  report: ApplyReport
}

/** One entry of the history of applied changes (`schema.history`). */
export interface SchemaApplication {
  id: string
  jobId: string
  environment: Environment
  actor: { type: 'user' | 'token'; id: string; name: string }
  fromHash: string | null
  toHash: string
  /**
   * `origin`: an apply of pending changes, or the starting schema of an
   * installation made from a package or with the example project.
   * `baseline` `unknown`: what was applied before was not known, so the
   * files were applied as they are.
   */
  summary: {
    origin?: 'apply' | 'package' | 'example'
    baseline: 'known' | 'unknown'
    counts: Record<string, number>
    changes: SchemaChange[]
    /** The migrations whose result it applied; `skipped` where nothing was applied before. */
    migrations?: AppliedMigration[]
    /** The production seeders it ran: `created`, or `skipped` when the record was there. */
    seeders?: SeederOutcome[]
  }
  backup: string | null
  invalidRecords: number
  /** ISO 8601, UTC. */
  createdAt: string
}

/** A migration whose result an apply applied. */
export interface AppliedMigration {
  id: string
  file: string
  /** What the installation that wrote it called it, in English. */
  description: string
  /** Absent in applies recorded before Croon kept them. */
  steps?: MigrationStepSummary[]
  /**
   * What each step did to the records, in the order of `steps`: null where
   * it was not counted (a migration recorded without running); absent in
   * applies recorded before Croon kept them.
   */
  outcomes?: (MigrationOutcome | null)[]
  skipped: boolean
}

/** What a step of a migration did to the records it went through or deleted. */
export interface MigrationOutcome {
  kept?: number
  changed?: number
  cleared?: number
  deleted?: number
}

/** A production seeder an apply ran. */
export interface SeederOutcome {
  id: string
  file: string
  model: string | null
  title: string
  outcome: 'created' | 'skipped'
}

/** What `schema.history` answers. */
export interface SchemaHistory {
  applications: SchemaApplication[]
  next: string | null
}

/**
 * The three counts the Changes screen and the apply dialog show, counted by
 * row as the list shows them: a field's type change with the settings that
 * follow it is one change, touching data when any part of it does.
 */
export interface ChangeCount {
  key: 'total' | 'safe' | 'data'
  count: number
  label: 'summaryTotal' | 'summarySafe' | 'summaryData'
}

export function changeCounts(changes: readonly SchemaChange[]): ChangeCount[] {
  const rows = changeRows(changes)
  const data = rows.filter((row) => rowTag(row) !== 'safe').length

  return [
    { key: 'total', count: rows.length, label: 'summaryTotal' },
    { key: 'safe', count: rows.length - data, label: 'summarySafe' },
    { key: 'data', count: data, label: 'summaryData' },
  ]
}

/**
 * Why the changes cannot be applied now, or null when they can: the files
 * are invalid, nothing is pending, a migration cannot run here, or a change
 * needs a migration none covers. `migrationMismatch` and `seederInvalid`
 * are keys under `panel.schemaApply.blocked`; the page already shows the
 * first two in its own box, and each change that needs a migration says
 * what to do in its own row.
 */
export type ApplyBlock =
  'invalid' | 'inSync' | 'migrationMismatch' | 'needsMigration' | 'seederInvalid' | null

export function applyBlock(result: SchemaChanges): ApplyBlock {
  if (!result.valid) return 'invalid'
  if (result.inSync && result.migrations.length === 0 && result.seeders.length === 0) {
    return 'inSync'
  }
  if (result.migrations.some((migration) => migration.problems.length > 0)) {
    return 'migrationMismatch'
  }
  if (result.changes.some((change) => change.needsMigration && !change.covered)) {
    return 'needsMigration'
  }
  if (result.seeders.some((seeder) => seeder.problems.length > 0)) return 'seederInvalid'

  return null
}

/**
 * How the last step is confirmed: in production by typing the project's
 * name, as for the gravest deletions; elsewhere with the button alone.
 */
export function confirmation(environment: Environment): 'typeName' | 'button' {
  return environment === 'production' ? 'typeName' : 'button'
}

/** The fields of a model that records would fail, those failed most first. */
export function invalidFields(model: ApplyInvalidModel): string[] {
  return Object.entries(model.fields)
    .sort(([a, countA], [b, countB]) => countB - countA || a.localeCompare(b))
    .map(([apiKey]) => apiKey)
}

/**
 * What a migration did, step by step, without full stops, since the history
 * lists migrations in one line. Its description stands in where its steps
 * were not kept, or where one names no model: one this installation never had.
 */
function historyMigrationName({ steps, description }: AppliedMigration, t: Translate): string {
  if (!steps?.length || steps.some(({ model }) => !model.label && !model.apiKey)) {
    return description
  }

  return steps.map((step) => describeMigrationStep(step, t).replace(/\.$/, '')).join('; ')
}

/** One migration an entry of the history ran: what it did, and to how many records. */
export interface HistoryMigration {
  id: string
  name: string
  /** Its steps' outcomes added up; null when they were not kept. */
  outcome: Required<MigrationOutcome> | null
}

/**
 * The migrations an entry of the history ran, named in the panel's
 * language with what they did to the records, and how many it recorded
 * without running.
 */
export function historyMigrations(
  application: SchemaApplication,
  t: Translate,
): {
  run: HistoryMigration[]
  skipped: number
} {
  const migrations = application.summary.migrations ?? []

  return {
    run: migrations
      .filter((migration) => !migration.skipped)
      .map((migration) => ({
        id: migration.id,
        name: historyMigrationName(migration, t),
        outcome: addedOutcomes(migration.outcomes),
      })),
    skipped: migrations.filter((migration) => migration.skipped).length,
  }
}

/** The outcomes of a migration's steps added up, or null when none was counted. */
function addedOutcomes(
  outcomes: readonly (MigrationOutcome | null)[] | undefined,
): Required<MigrationOutcome> | null {
  const counted = (outcomes ?? []).filter((outcome) => outcome !== null)

  if (counted.length === 0) return null

  const total = { kept: 0, changed: 0, cleared: 0, deleted: 0 }

  for (const outcome of counted) {
    total.kept += outcome.kept ?? 0
    total.changed += outcome.changed ?? 0
    total.cleared += outcome.cleared ?? 0
    total.deleted += outcome.deleted ?? 0
  }

  return total
}

/** How many seeders an entry of the history ran, by outcome. */
export function historySeeders(application: SchemaApplication): {
  created: number
  skipped: number
} {
  const seeders = application.summary.seeders ?? []

  return {
    created: seeders.filter((seeder) => seeder.outcome === 'created').length,
    skipped: seeders.filter((seeder) => seeder.outcome === 'skipped').length,
  }
}

/**
 * What an entry of the history says it was, as a key under
 * `panel.schemaApply.history`: the starting schema of an installation made
 * from a package or with the example (which has nothing to back up), files
 * applied as they were, what the apply did (`plan`, said by
 * `historyPlan()`), or files that differed only in how they were written.
 */
export function historyKind(
  application: SchemaApplication,
): 'package' | 'example' | 'files' | 'plan' | 'rewritten' {
  const origin = application.summary.origin ?? 'apply'

  if (origin !== 'apply') return origin
  if (application.summary.baseline === 'unknown') return 'files'

  return historyPlan(application).length > 0 ? 'plan' : 'rewritten'
}

/**
 * One part of what an apply did, a phrase with its count, under
 * `panel.schemaApply.done`.
 */
export interface HistoryPlanPart {
  key: string
  count: number
}

/** The kinds of change the history counts by name; the rest are "other changes". */
const NAMED_CHANGES = new Set<SchemaChangeKind>([
  'locale.added',
  'locale.removed',
  'model.added',
  'model.removed',
  'field.added',
  'field.removed',
  'model.changed',
  'field.changed',
])

/**
 * What an apply did, part by part, in a fixed order: languages, models,
 * and fields added or removed, models and fields changed (each counted
 * once, however many of its parts changed), other changes (the menu, the
 * order, a language's name), the migrations it ran, and the records of
 * initial data it created.
 */
export function historyPlan(application: SchemaApplication): HistoryPlanPart[] {
  const changes = application.summary.changes
  const count = (kind: SchemaChangeKind) => changes.filter((change) => change.kind === kind).length
  const distinct = (kind: SchemaChangeKind, id: (change: SchemaChange) => string | undefined) =>
    new Set(changes.filter((change) => change.kind === kind).map(id)).size

  const parts: HistoryPlanPart[] = [
    { key: 'languagesAdded', count: count('locale.added') },
    { key: 'languagesRemoved', count: count('locale.removed') },
    { key: 'modelsAdded', count: count('model.added') },
    { key: 'modelsRemoved', count: count('model.removed') },
    { key: 'fieldsAdded', count: count('field.added') },
    { key: 'fieldsRemoved', count: count('field.removed') },
    { key: 'modelsChanged', count: distinct('model.changed', (change) => change.model?.id) },
    { key: 'fieldsChanged', count: distinct('field.changed', (change) => change.field?.id) },
    {
      key: 'othersChanged',
      count: changes.filter((change) => !NAMED_CHANGES.has(change.kind)).length,
    },
    {
      key: 'migrations',
      count: (application.summary.migrations ?? []).filter((migration) => !migration.skipped)
        .length,
    },
    { key: 'seeders', count: historySeeders(application).created },
  ]

  return parts.filter((part) => part.count > 0)
}

/** What an apply did, in one sentence; empty when it did nothing `historyPlan()` counts. */
export function describeHistoryPlan(
  parts: readonly HistoryPlanPart[],
  t: Translate,
  list: JoinList,
): string {
  const phrases = parts.map((part) =>
    t(`panel.schemaApply.done.${part.key}`, { n: part.count }, part.count),
  )

  if (phrases.length === 0) return ''

  const sentence = list(phrases)

  return t('panel.schemaApply.done.sentence', {
    plan: sentence.charAt(0).toLocaleUpperCase() + sentence.slice(1),
  })
}

/** Whether an entry of the history says whether a backup was made: only applies of changes make one. */
export function historyTellsBackup(application: SchemaApplication): boolean {
  return application.backup !== null || (application.summary.origin ?? 'apply') === 'apply'
}

/** One stage of a confirmed apply, as the dialog shows it. */
export interface ApplyStage {
  key: 'backup' | 'verify' | 'migrate' | 'apply' | 'seed'
  state: 'waiting' | 'active' | 'done'
  /** Whole percent while active; null while a backup does not know its total yet. */
  percent: number | null
}

/** Whole percent of `processed` out of `total`; null while the total is not known. */
function percentOf(processed: number, total: number): number | null {
  return total === 0 ? null : Math.min(100, Math.floor((processed / total) * 100))
}

/** How long the panel waits before asking again while the backup waits to be verified. */
export const VERIFY_WAIT_MS = 2000

/**
 * Whether an apply waits for another backup to end before its own backup
 * can be verified: it is at the verify stage with no verification under way,
 * so the next batch would only ask again, and the panel waits a moment first.
 */
export function waitsToVerify(report: ApplyReport | null | undefined): boolean {
  return report?.stage === 'verify' && !report.verifyProgress
}

/**
 * The stages of a confirmed apply: the backup, when one is made as part of
 * applying, and its verification (waiting while the backup is made; left
 * out of an apply whose backup was made before Croon verified it), the
 * migrations, when any run, applying itself, and the production seeders,
 * when any run.
 */
export function applyStages(report: ApplyReport): ApplyStage[] {
  const stage = report.stage ?? 'apply'
  const order = ['backup', 'verify', 'migrate', 'apply', 'seed', 'done']
  const position = order.indexOf(stage)
  const stages: ApplyStage[] = []

  if (report.backupProgress) {
    const { processed, total } = report.backupProgress

    stages.push({
      key: 'backup',
      state: stage === 'backup' ? 'active' : 'done',
      percent: stage !== 'backup' ? 100 : percentOf(processed, total),
    })
  }

  if (report.verifyProgress || (report.backupProgress && stage === 'backup')) {
    const { processed, total } = report.verifyProgress ?? { processed: 0, total: 0 }
    const here = order.indexOf('verify')

    stages.push({
      key: 'verify',
      state: position < here ? 'waiting' : position === here ? 'active' : 'done',
      percent: position > here ? 100 : position < here ? 0 : percentOf(processed, total),
    })
  }

  if (report.migrateProgress) {
    const { processed, total } = report.migrateProgress
    const here = order.indexOf('migrate')

    stages.push({
      key: 'migrate',
      state: position < here ? 'waiting' : position === here ? 'active' : 'done',
      percent: position > here ? 100 : position < here ? 0 : (percentOf(processed, total) ?? 100),
    })
  }

  const applyAt = order.indexOf('apply')

  stages.push({
    key: 'apply',
    state: position < applyAt ? 'waiting' : position === applyAt ? 'active' : 'done',
    percent: position > applyAt ? 100 : null,
  })

  if (report.seedProgress) {
    const { processed, total } = report.seedProgress
    const here = order.indexOf('seed')

    stages.push({
      key: 'seed',
      state: position < here ? 'waiting' : position === here ? 'active' : 'done',
      percent: position > here ? 100 : position < here ? 0 : (percentOf(processed, total) ?? 100),
    })
  }

  return stages
}

/** A count of what the check found for a step, with some of the records. */
export interface MigrationCheckRow {
  key: ValueOutcome | 'invalid' | 'conflicts' | 'deleted'
  count: number
  samples: string[]
}

/** One step of a pending migration with what the check found for it. */
export interface MigrationStepReport {
  key: string
  step: MigrationStepSummary
  rows: MigrationCheckRow[]
  examples: MigrationExample[]
  /** Records whose values would clash in a unique field: confirming is refused. */
  conflicts: number
}

/** One pending migration of an apply, with its steps as checked. */
export interface MigrationReport {
  migration: PendingMigration
  steps: MigrationStepReport[]
}

/**
 * The pending migrations of an apply's report, each step with the counts
 * its check found: records kept, changed, and cleared (those with any),
 * records left invalid, unique clashes, and records deleted. Migrations
 * an earlier apply already ran are not run again, so they are left out.
 */
export function migrationReports(report: ApplyReport): MigrationReport[] {
  const checks = Array.isArray(report.migrationChecks) ? {} : (report.migrationChecks ?? {})

  return (report.migrations ?? [])
    .filter((migration) => migration.state === 'pending')
    .map((migration) => ({
      migration,
      steps: migration.steps.map((step, index) => {
        const key = `${migration.id}:${index}`
        const check = checks[key] ?? {}
        const tally = (value: Tally | undefined) => value ?? { count: 0, samples: [] }
        const rows: MigrationCheckRow[] = [
          ...(check.deleted ? [{ key: 'deleted' as const, ...check.deleted }] : []),
          ...VALUE_OUTCOMES.map((outcome) => ({
            key: outcome,
            ...tally(check.records?.[outcome]),
          })),
          { key: 'invalid' as const, ...tally(check.invalid) },
          { key: 'conflicts' as const, ...tally(check.uniqueConflicts) },
        ].filter((row) => row.count > 0)

        return {
          key,
          step,
          rows,
          examples: check.examples ?? [],
          conflicts: tally(check.uniqueConflicts).count,
        }
      }),
    }))
}

/** Whether a unique clash found by the check keeps the apply from being confirmed. */
export function migrationConflicts(report: ApplyReport): boolean {
  return migrationReports(report).some((migration) =>
    migration.steps.some((step) => step.conflicts > 0),
  )
}

/**
 * The records a count links to: none when the examples below it already
 * link every one of them, so the same titles are not listed twice; all its
 * samples when it has records the examples leave out. Any row with a count
 * and samples, a migration step's or a conversion's.
 */
export function rowLinks<Row extends Pick<MigrationCheckRow, 'count' | 'samples'>>(
  row: Row,
  examples: readonly MigrationExample[],
): string[] {
  const shown = new Set(examples.map((example) => example.id))
  const covered = row.count === row.samples.length && row.samples.every((id) => shown.has(id))

  return covered ? [] : row.samples
}

/**
 * The records an apply's report names (samples of each count and the
 * examples), by the model they belong to, so the dialog can name them by
 * their titles.
 */
export function namedRecords(report: ApplyReport): Map<string, string[]> {
  const byModel = new Map<string, Set<string>>()

  for (const migration of migrationReports(report)) {
    for (const step of migration.steps) {
      const ids = byModel.get(step.step.model.id) ?? new Set<string>()

      for (const row of step.rows) {
        if (row.key !== 'kept') row.samples.forEach((id) => ids.add(id))
      }
      step.examples.forEach((example) => ids.add(example.id))
      byModel.set(step.step.model.id, ids)
    }
  }

  return new Map([...byModel].map(([model, ids]) => [model, [...ids].slice(0, 100)]))
}

/**
 * A value of an example as one short line: a text as it is, a translated
 * value as its languages (`en: Hello · ca: Hola`), a list joined, and
 * anything else as JSON; `empty` (the translated word) when there is none.
 */
export function exampleText(value: unknown, empty: string): string {
  if (value === null || value === undefined || value === '') return empty
  if (typeof value === 'string') return value
  if (typeof value === 'number' || typeof value === 'boolean') return String(value)
  if (Array.isArray(value)) {
    if (value.length === 0) return empty

    return value.every((item) => typeof item !== 'object' || item === null)
      ? value.map(String).join(', ')
      : JSON.stringify(value)
  }

  const entries = Object.entries(value as Record<string, unknown>)

  if (entries.length === 0) return empty

  return entries.every(([, item]) => typeof item !== 'object' || item === null)
    ? entries.map(([key, item]) => `${key}: ${exampleText(item, empty)}`).join(' · ')
    : JSON.stringify(value)
}
