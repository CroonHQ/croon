import { fieldVariants, variantOf, variantText } from './fieldVariants'
import type { ModelKind } from './types'

/** What a pending schema change does, as `schema.changes` names it. */
export type SchemaChangeKind =
  | 'locale.added'
  | 'locale.removed'
  | 'locale.changed'
  | 'locale.primaryChanged'
  | 'locales.reordered'
  | 'model.added'
  | 'model.removed'
  | 'model.changed'
  | 'field.added'
  | 'field.removed'
  | 'field.changed'
  | 'navigation.changed'
  | 'modelOrder.changed'

/** A field as a pending change names it, with the settings that tell its variant. */
export interface SchemaChangeField {
  id: string
  apiKey: string
  label: string
  type: string
  /** Missing from reports kept before they carried it. */
  settings?: Record<string, unknown>
}

export interface SchemaChangeModel {
  id: string
  apiKey: string
  label: string
  kind: ModelKind
  /** Whether sites read its records without a token. */
  publicRead?: boolean
  /** Its fields, for a model added (`model.added`). */
  fields?: SchemaChangeField[]
}

/**
 * A property that changed; `from` and `to` come with those that explain it
 * alone, and a type change also has the settings before and after.
 */
export interface SchemaChangeDetail {
  property: string
  from?: unknown
  to?: unknown
  fromSettings?: Record<string, unknown>
  toSettings?: Record<string, unknown>
}

/** One difference between the applied schema and the files. */
export interface SchemaChange {
  kind: SchemaChangeKind
  touchesData: boolean
  /** Applying it needs an explicit migration, which decides what happens to stored values. */
  needsMigration: boolean
  /** Whether a pending migration covers it (`migration`), so it can be applied. */
  covered: boolean
  migration: string | null
  model: SchemaChangeModel | null
  field: SchemaChangeField | null
  /** `status`: whether sites read the language (`public`) or only previews do (`hidden`). */
  locale: { code: string; name: string; status?: 'public' | 'hidden' } | null
  details: SchemaChangeDetail[]
}

/** What a step of a migration does to stored content. */
export type MigrationStepKind = 'convertField' | 'translateField' | 'deleteModel'

/** What decides the shape of a field's stored values. */
export interface FieldShape {
  type: string
  localized: boolean
  /** Its settings, which tell variants of a type apart; in a migration's summary only. */
  settings?: Record<string, unknown>
}

/** One step of a migration, as `schema.changes` summarizes it. */
export interface MigrationStepSummary {
  kind: MigrationStepKind
  model: { id: string; apiKey: string; label: string }
  field: { id: string; apiKey: string; label: string } | null
  from: FieldShape | null
  to: FieldShape | null
  options: {
    type?: string
    settings?: Record<string, unknown>
    localized?: boolean
    fromLocale?: string | null
    copyToAll?: boolean
  }
  /** The records of its model here, which it goes through or deletes; null when not counted. */
  records?: number | null
}

/** Why a migration cannot run on this installation. */
export interface MigrationProblem {
  /** The step it concerns, or null for the whole migration. */
  step: number | null
  code:
    'field_differs' | 'step_invalid' | 'files_differ' | 'files_model_present' | 'baseline_unknown'
  expected?: FieldShape | null
  found?: FieldShape | null
  /** Why the step cannot be made (`step_invalid`): codes by setting, as the server names them. */
  errors?: Record<string, string>
}

/**
 * A migration this installation has not finished: `pending` runs before
 * the files are applied, `waiting` already ran in an apply that did not
 * finish, `skipped` is recorded without running on an installation that
 * applied nothing yet.
 */
export interface PendingMigration {
  id: string
  file: string
  description: string
  /** ISO 8601, UTC. */
  createdAt: string
  fromHash: string | null
  toHash: string | null
  state: 'pending' | 'waiting' | 'skipped'
  steps: MigrationStepSummary[]
  problems: MigrationProblem[]
}

/** Why a production seeder cannot run on this installation. */
export interface SeederProblem {
  code:
    | 'model_missing'
    | 'values_invalid'
    | 'asset_missing'
    | 'asset_invalid'
    | 'not_unique'
    | 'locales_unknown'
  modelId?: string
  /** Codes by field (`values_invalid`, `not_unique`) or by check (`asset_invalid`), as the server names them. */
  errors?: Record<string, string>
  asset?: string
  file?: string
  /** The languages left out (`locales_unknown`). */
  locales?: string[]
}

/** What running a seeder does differently from its file. */
export interface SeederNote {
  code: 'locales_dropped' | 'singleton_exists'
  locales?: string[]
}

/**
 * A record marked as initial data in another installation that this one
 * does not have yet: it is created after the files are applied, only if
 * it still does not exist.
 */
export interface PendingSeeder {
  id: string
  file: string
  model: { id: string; apiKey: string; label: string } | null
  title: string
  status: 'published' | 'draft'
  problems: SeederProblem[]
  notes: SeederNote[]
}

/** What `schema.changes` answers. */
export interface SchemaChanges {
  valid: boolean
  errors: Record<string, string>
  /** The line of each error's path in its file, when it could be found. */
  errorLines: Record<string, number>
  hash: string | null
  appliedHash: string | null
  inSync: boolean
  baseline: 'known' | 'unknown'
  changes: SchemaChange[]
  migrations: PendingMigration[]
  /** The production seeders not run here yet, in the order they run. */
  seeders: PendingSeeder[]
}

/**
 * What the Changes screen shows: the files' errors (`invalid`), that what
 * was applied is not known (`unknownBaseline`), that the database matches
 * the files (`inSync`), that the files differ from the applied schema only
 * in how they are written, with no change to list (`rewritten`), or the
 * changes.
 */
export type SchemaChangesState = 'invalid' | 'unknownBaseline' | 'inSync' | 'rewritten' | 'changes'

export function changesState(result: SchemaChanges): SchemaChangesState {
  if (!result.valid) return 'invalid'
  if (result.baseline === 'unknown') return 'unknownBaseline'
  if (result.changes.length > 0 || result.migrations.length > 0 || result.seeders.length > 0) {
    return 'changes'
  }

  return result.inSync ? 'inSync' : 'rewritten'
}

/**
 * The changes of the screen's sections: the languages, then each model
 * with its fields, in the order the server lists them, then the editorial
 * menu and the model order together.
 */
export interface SchemaChangeGroup {
  key: string
  kind: 'languages' | 'model' | 'arrangement'
  model: SchemaChangeModel | null
  changes: SchemaChange[]
}

export function groupChanges(changes: readonly SchemaChange[]): SchemaChangeGroup[] {
  const languages: SchemaChange[] = []
  const arrangement: SchemaChange[] = []
  const models = new Map<string, SchemaChangeGroup>()

  for (const change of changes) {
    if (change.model) {
      const group = models.get(change.model.id) ?? {
        key: `model-${change.model.id}`,
        kind: 'model' as const,
        model: change.model,
        changes: [],
      }

      group.changes.push(change)
      models.set(change.model.id, group)
    } else if (change.kind.startsWith('locale')) {
      languages.push(change)
    } else {
      arrangement.push(change)
    }
  }

  return [
    ...(languages.length > 0
      ? [{ key: 'languages', kind: 'languages' as const, model: null, changes: languages }]
      : []),
    ...models.values(),
    ...(arrangement.length > 0
      ? [{ key: 'arrangement', kind: 'arrangement' as const, model: null, changes: arrangement }]
      : []),
  ]
}

/**
 * The tag of a change: it needs a migration none covers (`migration`,
 * which blocks applying), one covers it (`covered`), it touches data, or
 * it is safe.
 */
export type SchemaChangeTag = 'migration' | 'covered' | 'data' | 'safe'

/** Tags from the gravest to the mildest, so a row is tagged by its gravest change. */
const TAG_ORDER: SchemaChangeTag[] = ['migration', 'covered', 'data', 'safe']

export function changeTag(change: SchemaChange): SchemaChangeTag {
  if (change.needsMigration) return change.covered ? 'covered' : 'migration'

  return change.touchesData ? 'data' : 'safe'
}

/** Translates a key, choosing the plural form for `plural` when given, as vue-i18n's `t` does. */
export type Translate = (key: string, params?: Record<string, unknown>, plural?: number) => string

/** Joins words into a list in the panel's language ("a, b, and c"), as `Intl.ListFormat` does. */
export type JoinList = (items: string[]) => string

const joinWithCommas: JoinList = (items) => items.join(', ')

/**
 * The name the field type picker gives a type with these settings
 * (Markdown text rather than `longText`); the type's API name when no
 * variant of it is installed, such as the type of a package removed since.
 */
export function fieldTypeLabel(
  type: string,
  settings: Record<string, unknown> | undefined,
  t: Translate,
): string {
  if (!fieldVariants().some((variant) => variant.type === type)) return type

  return t(variantText(variantOf(type, settings ?? {}), 'label'))
}

/** A field named with its type, as the lists of a model's fields show it: `Title (Single-line text)`. */
function fieldWithType(field: SchemaChangeField, t: Translate): string {
  return `${field.label || field.apiKey} (${fieldTypeLabel(field.type, field.settings, t)})`
}

/**
 * A sentence for a step of a migration: the field it converts, the
 * translation it turns on or off, or the model whose records it deletes.
 * Types are named as the field type picker names them.
 */
export function describeMigrationStep(step: MigrationStepSummary, t: Translate): string {
  const names = {
    model: step.model.label || step.model.apiKey,
    field: step.field?.label || step.field?.apiKey || '',
  }

  switch (step.kind) {
    case 'convertField':
      return t('panel.schemaChanges.migrationSteps.convertField', {
        ...names,
        from: step.from ? fieldTypeLabel(step.from.type, step.from.settings, t) : '',
        to: step.to
          ? fieldTypeLabel(step.to.type, step.to.settings ?? step.options.settings, t)
          : '',
      })
    case 'translateField':
      return t(
        step.options.localized === true
          ? 'panel.schemaChanges.migrationSteps.translationOn'
          : 'panel.schemaChanges.migrationSteps.translationOff',
        names,
      )
    case 'deleteModel':
      return t('panel.schemaChanges.migrationSteps.deleteModel', names)
  }
}

/**
 * What a step does to the records here, before applying: how many it goes
 * through, or deletes; null when they were not counted (a migration that
 * already ran, or one recorded without running).
 */
export function describeStepRecords(step: MigrationStepSummary, t: Translate): string | null {
  if (step.records === null || step.records === undefined) return null

  const count = step.records
  const key = step.kind === 'deleteModel' ? 'deletes' : 'rewrites'

  return t(
    `panel.schemaChanges.migrationRecords.${count === 0 ? 'none' : key}`,
    { n: count, model: step.model.label || step.model.apiKey },
    count,
  )
}

/**
 * What a migration is called on screen: the sentence of its one step, or
 * how many steps it has, in the panel's language. Its description, which
 * the installation that wrote it phrased in English, stays a detail.
 */
export function migrationTitle(migration: PendingMigration, t: Translate): string {
  const [first] = migration.steps

  if (migration.steps.length === 1 && first) return describeMigrationStep(first, t)

  return t(
    'panel.schemaChanges.migrationTitle',
    { n: migration.steps.length },
    migration.steps.length,
  )
}

/**
 * The records sentence of a migration of one step, shown under its title,
 * which already says what the step does; null for more steps, each of
 * which says it in its own line, or when the records were not counted.
 */
export function migrationRecords(migration: PendingMigration, t: Translate): string | null {
  const [first] = migration.steps

  return migration.steps.length === 1 && first ? describeStepRecords(first, t) : null
}

/**
 * A sentence for why a migration cannot run here, naming its step and, for
 * a step that cannot be made, the server's errors (`settings.models:
 * invalid_reference`).
 */
export function describeMigrationProblem(problem: MigrationProblem, t: Translate): string {
  const shape = (value: FieldShape | null | undefined) =>
    value
      ? `${fieldTypeLabel(value.type, value.settings, t)}${value.localized ? ' · ' + t('panel.schemaChanges.translated') : ''}`
      : '—'

  return t(`panel.schemaChanges.migrationProblems.${problem.code}`, {
    step: (problem.step ?? 0) + 1,
    expected: shape(problem.expected),
    found: shape(problem.found),
    errors: Object.entries(problem.errors ?? {})
      .map(([key, code]) => `${key}: ${code}`)
      .join(', '),
  })
}

/**
 * A sentence for why a seeder cannot run here, or for what running it will
 * do differently, with the server's errors (`name: not_unique`).
 */
export function describeSeederIssue(issue: SeederProblem | SeederNote, t: Translate): string {
  const errors = 'errors' in issue ? issue.errors : undefined

  return t(`panel.schemaChanges.seederIssues.${issue.code}`, {
    errors: Object.entries(errors ?? {})
      .map(([key, code]) => `${key}: ${code}`)
      .join(', '),
    locales: 'locales' in issue ? (issue.locales ?? []).join(', ') : '',
    file: 'file' in issue ? (issue.file ?? '') : '',
  })
}

/** One line of a change: a sentence, or a rename shown as the old and new API names. */
export interface SchemaChangeLine {
  text: string
  rename?: { from: string; to: string }
}

/** Properties whose changes have a sentence of their own rather than a place in the list of names. */
const OWN_LINES = new Set([
  'apiKey',
  'kind',
  'type',
  'localized',
  'required',
  'fieldOrder',
  'label',
  'publicRead',
])

/**
 * One row of the list: a change, with the changes of the same model or
 * field that read best as part of it (`folded`): a field's settings,
 * validations, or editor that change with its type, or several of them
 * that change together, said in one sentence. Every change still counts
 * on its own in the summary.
 */
export interface SchemaChangeRow {
  key: string
  change: SchemaChange
  folded: SchemaChange[]
}

/** Whether a change is of a property without a sentence of its own, such as a field's settings. */
function isSettingsChange(change: SchemaChange): boolean {
  return (
    (change.kind === 'field.changed' || change.kind === 'model.changed') &&
    change.details.every((detail) => !OWN_LINES.has(detail.property))
  )
}

/** The model or field whose settings a change changes. */
function settingsOwner(change: SchemaChange): string | null {
  if (!isSettingsChange(change)) return null
  if (change.kind === 'field.changed' && change.field) return `field-${change.field.id}`

  return change.model ? `model-${change.model.id}` : null
}

/**
 * The rows of a list of changes, in its order: a field's type change takes
 * in the settings changes of that field (the server lists a type before
 * them), and the settings changes of one model or field without a type
 * change become one row.
 */
export function changeRows(changes: readonly SchemaChange[]): SchemaChangeRow[] {
  const rows: SchemaChangeRow[] = []
  const hosts = new Map<string, SchemaChangeRow>()

  changes.forEach((change, index) => {
    const owner = settingsOwner(change)
    const host = owner ? hosts.get(owner) : undefined

    if (host) {
      host.folded.push(change)

      return
    }

    const row: SchemaChangeRow = { key: String(index), change, folded: [] }
    rows.push(row)

    if (owner) hosts.set(owner, row)
    if (change.field && change.details.some((detail) => detail.property === 'type')) {
      hosts.set(`field-${change.field.id}`, row)
    }
  })

  return rows
}

/** The tag of a row: that of its gravest change. */
export function rowTag(row: SchemaChangeRow): SchemaChangeTag {
  const tags = [row.change, ...row.folded].map(changeTag)

  return TAG_ORDER.find((tag) => tags.includes(tag)) ?? 'safe'
}

/** The sentences of a row: its change's, with what was folded into it. */
export function describeRow(
  row: SchemaChangeRow,
  t: Translate,
  list: JoinList = joinWithCommas,
): SchemaChangeLine[] {
  if (row.folded.length === 0) return describeChange(row.change, t, list)

  const folded = row.folded.flatMap((change) => change.details)

  if (isSettingsChange(row.change)) {
    return describeChange({ ...row.change, details: [...row.change.details, ...folded] }, t, list)
  }

  return [
    ...describeChange(row.change, t, list),
    {
      text: t('panel.schemaChanges.settingsFollowType', {
        names: propertyNames(
          folded.map((detail) => detail.property),
          'field',
          t,
          list,
        ),
      }),
    },
  ]
}

/** Properties named in words (`validations`, `editor and help text`), or by their key when unknown. */
function propertyNames(
  properties: string[],
  on: 'field' | 'model',
  t: Translate,
  list: JoinList,
): string {
  return list(
    [...new Set(properties)].map((property) => {
      const key = `panel.schemaChanges.properties.${on}.${property}`
      const word = t(key)

      return word === key ? property : word
    }),
  )
}

/**
 * The sentences that describe a change, read from the change alone: its
 * model, field, or language, and its details. Types are named as the
 * field type picker names them, and properties without a sentence of
 * their own are named in words together in one line.
 */
export function describeChange(
  change: SchemaChange,
  t: Translate,
  list: JoinList = joinWithCommas,
): SchemaChangeLine[] {
  const locale = change.locale ?? { code: '', name: '' }
  const field = change.field ?? { apiKey: '', label: '', type: '', settings: {} }
  const fieldParams = { ...field, type: fieldTypeLabel(field.type, field.settings, t) }
  const details = new Map(change.details.map((detail) => [detail.property, detail]))
  const text = (key: string, params?: Record<string, unknown>) => ({
    text: t(`panel.schemaChanges.${key}`, params),
  })

  switch (change.kind) {
    case 'locale.added':
      return [
        text(change.locale?.status === 'hidden' ? 'localeAddedHidden' : 'localeAdded', locale),
      ]
    case 'locale.removed':
      return [text('localeRemoved', locale)]
    case 'locale.primaryChanged':
      return [text('primaryChanged', { ...locale, from: String(details.get('primary')?.from) })]
    case 'locales.reordered':
      return [text('localesReordered')]
    case 'locale.changed':
      return change.details.map((detail) =>
        detail.property === 'name'
          ? text('localeRenamed', { code: locale.code, from: detail.from, to: detail.to })
          : text(detail.to === 'hidden' ? 'localeHidden' : 'localePublic', locale),
      )
    case 'model.added':
      return addedModelLines(change.model, t, list)
    case 'model.removed':
      return [text(change.model?.kind === 'block' ? 'blockRemoved' : 'modelRemoved')]
    case 'field.added':
      return [text(change.touchesData ? 'fieldAddedRequired' : 'fieldAdded', fieldParams)]
    case 'field.removed':
      return [text('fieldRemoved', fieldParams)]
    case 'navigation.changed':
      return [text('navigationChanged')]
    case 'modelOrder.changed':
      return [text('modelOrderChanged')]
    case 'model.changed':
    case 'field.changed':
      return changedLines(change, details, t, list)
  }
}

/**
 * The lines of a model added: what it is, whether sites read its records
 * without a token (models whose records sites read), and its fields.
 */
function addedModelLines(
  model: SchemaChangeModel | null,
  t: Translate,
  list: JoinList,
): SchemaChangeLine[] {
  const kind = model?.kind ?? 'collection'
  const fields = model?.fields ?? []
  const lines = [
    { text: t(`panel.schemaChanges.${kind === 'block' ? 'blockAdded' : 'modelAdded'}`) },
  ]

  if ((kind === 'collection' || kind === 'singleton') && model?.publicRead !== undefined) {
    lines.push({
      text: t(`panel.schemaChanges.${model.publicRead ? 'modelPublicRead' : 'modelPrivateRead'}`),
    })
  }

  lines.push({
    text:
      fields.length === 0
        ? t('panel.schemaChanges.modelNoFields')
        : t('panel.schemaChanges.modelFields', {
            fields: list(fields.map((field) => fieldWithType(field, t))),
          }),
  })

  return lines
}

/** The lines of a model or field whose properties changed. */
function changedLines(
  change: SchemaChange,
  details: Map<string, SchemaChangeDetail>,
  t: Translate,
  list: JoinList,
): SchemaChangeLine[] {
  const onField = change.kind === 'field.changed'
  const prefix = onField ? 'field' : 'model'
  // Sentences about a field name it; a model's are already under its name.
  const field = change.field ? { label: change.field.label, apiKey: change.field.apiKey } : {}
  const lines: SchemaChangeLine[] = []
  const say = (key: string, params: Record<string, unknown> = {}) =>
    lines.push({ text: t(`panel.schemaChanges.${key}`, { ...field, ...params }) })
  const rename = details.get('apiKey')

  if (rename) {
    lines.push({
      text: t(`panel.schemaChanges.${prefix}Renamed`, field),
      rename: { from: String(rename.from), to: String(rename.to) },
    })
  }

  const label = details.get('label')
  const kind = details.get('kind')
  const type = details.get('type')
  const localized = details.get('localized')
  const required = details.get('required')
  const publicRead = details.get('publicRead')

  if (label) say(`${prefix}Relabelled`, { from: label.from, to: label.to })
  if (kind) {
    say('kindChanged', {
      from: t(`panel.kinds.${String(kind.from)}`),
      to: t(`panel.kinds.${String(kind.to)}`),
    })
  }
  if (type) {
    say('typeChanged', {
      from: fieldTypeLabel(String(type.from), type.fromSettings, t),
      to: fieldTypeLabel(String(type.to), type.toSettings, t),
    })
  }
  if (localized) say(localized.to === true ? 'translationOn' : 'translationOff')
  if (required) say(required.to === true ? 'requiredOn' : 'requiredOff')
  if (publicRead) say(publicRead.to === true ? 'publicReadOn' : 'publicReadOff')
  if (details.has('fieldOrder')) say('fieldOrder')

  const others = change.details
    .map((detail) => detail.property)
    .filter((property) => !OWN_LINES.has(property))

  if (others.length > 0) {
    say(`${prefix}Properties`, { names: propertyNames(others, prefix, t, list) })
  }

  return lines
}

/**
 * The parts of what applying will do, each a phrase with its count, in a
 * fixed order: languages, models, and fields added or removed, models and
 * fields changed, other changes (the menu, the order, a language's name),
 * the migrations with the records they go through, and the records of
 * initial data created. Keys under `panel.schemaChanges.plan`.
 */
export interface ApplyPlanPart {
  key: string
  count: number
  records?: number
}

export function applyPlan(result: SchemaChanges): ApplyPlanPart[] {
  const count = (kind: SchemaChangeKind) =>
    result.changes.filter((change) => change.kind === kind).length
  const distinct = (kind: SchemaChangeKind, id: (change: SchemaChange) => string | undefined) =>
    new Set(result.changes.filter((change) => change.kind === kind).map(id)).size
  const counted = new Set<SchemaChangeKind>([
    'locale.added',
    'locale.removed',
    'model.added',
    'model.removed',
    'field.added',
    'field.removed',
    'model.changed',
    'field.changed',
  ])
  const pending = result.migrations.filter((migration) => migration.state === 'pending')
  const records = new Map<string, number>()

  for (const step of pending.flatMap((migration) => migration.steps)) {
    records.set(step.model.id, Math.max(records.get(step.model.id) ?? 0, step.records ?? 0))
  }

  const parts: ApplyPlanPart[] = [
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
      count: result.changes.filter((change) => !counted.has(change.kind)).length,
    },
    {
      key: 'migrations',
      count: pending.length,
      records: [...records.values()].reduce((total, value) => total + value, 0),
    },
    { key: 'seeders', count: result.seeders.length },
  ]

  return parts.filter((part) => part.count > 0)
}

/** What applying will do in one sentence, from `applyPlan()`; empty when it does nothing listed. */
export function describeApplyPlan(
  parts: readonly ApplyPlanPart[],
  t: Translate,
  list: JoinList = joinWithCommas,
): string {
  const phrases = parts.map((part) =>
    part.key === 'migrations' && part.records
      ? t(
          'panel.schemaChanges.plan.migrationsOnRecords',
          {
            n: part.count,
            records: t('panel.schemaChanges.plan.records', { n: part.records }, part.records),
          },
          part.count,
        )
      : t(`panel.schemaChanges.plan.${part.key}`, { n: part.count }, part.count),
  )

  if (phrases.length === 0) return ''

  const sentence = list(phrases)

  return t('panel.schemaChanges.plan.sentence', {
    plan: sentence.charAt(0).toLocaleUpperCase() + sentence.slice(1),
  })
}

/** One error in the schema files, split for display. */
export interface SchemaFileError {
  key: string
  file: string
  path: string | null
  line: number | null
  code: string
}

/**
 * The files' errors in the order the server gave them, each split into its
 * file and JSON path (`models/news.json: fields.2.type`) with its line.
 */
export function schemaFileErrors(
  result: Pick<SchemaChanges, 'errors' | 'errorLines'>,
): SchemaFileError[] {
  return Object.entries(result.errors).map(([key, code]) => {
    const separator = key.indexOf(': ')

    return {
      key,
      file: separator === -1 ? key : key.slice(0, separator),
      path: separator === -1 ? null : key.slice(separator + 2),
      line: result.errorLines[key] ?? null,
      code,
    }
  })
}
