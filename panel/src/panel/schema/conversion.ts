import { variantOf, type FieldVariant } from './fieldVariants'
import { longTextFormat } from './fieldTypes'
import type { MigrationExample } from './schemaApply'
import type { Field, FieldTypeName, ValidationName } from './types'

/** Where a job stands: see `JobState` on the server. */
export type JobState = 'checking' | 'checked' | 'converting' | 'done' | 'cancelled' | 'failed'

/** How a converted value fared, from best to worst. */
export type ValueOutcome = 'kept' | 'changed' | 'cleared'

export const VALUE_OUTCOMES: ValueOutcome[] = ['kept', 'changed', 'cleared']

/**
 * Refusals of a write because the model's records are locked: a field
 * being converted, or a migration waiting for an apply. The schema is
 * read again to show why.
 */
export const WRITE_LOCKS = ['converting', 'migration_waiting']

/** Records counted with an outcome, and some of their IDs. */
export interface Tally {
  count: number
  samples: string[]
}

/** What converting a field does to the schema besides its type. */
export interface SchemaAdjustments {
  validations: ValidationName[]
  editor: { from: string; to: string } | null
  default: ValueOutcome | null
  titleField: boolean
  references: { field: string; setting: string }[]
}

/** The report of a field conversion job; parts appear as the job advances. */
export interface ConversionReport {
  records?: Record<ValueOutcome, Tally>
  uniqueConflicts?: Tally
  /** Records whose converted values break a validation the field keeps. */
  invalid?: Tally
  /**
   * The value before and after of the first records the conversion
   * rewrites or clears, shortened; left out for those who may not read
   * the records of every model it goes through.
   */
  examples?: MigrationExample[]
  schema?: SchemaAdjustments
  converted?: Record<ValueOutcome, number>
  /**
   * IDs of the models whose records it goes through: the field's own, or
   * for a field of a block the models that hold its blocks.
   */
  models?: string[]
}

/** A change of type: the field becomes `type` with `settings`. */
export interface TypeChange {
  type: FieldTypeName
  settings: Record<string, unknown>
}

/**
 * A change of translation: off keeps the value of `fromLocale`; on stores
 * the shared value in the primary language, or in every one with `copyToAll`.
 */
export interface TranslationChange {
  localized: boolean
  fromLocale?: string
  copyToAll?: boolean
}

/** What a conversion makes of a field, as `fields.convert` takes it. */
export type FieldChange = TypeChange | TranslationChange

export interface ConversionJob {
  id: string
  kind: string
  subject: string
  state: JobState
  input: FieldChange & {
    modelId: string
    fieldId: string
    from: Field
  }
  progress: { processed: number; total: number }
  report: ConversionReport
  /** Whether records changed after the check started, so it must be made again. */
  stale: boolean
  /** Why the last run could not advance, such as `schema_locked`, or why the job failed. */
  error: string | null
}

/** A type a field can become, as `fields.conversions` lists it. */
export interface ConversionTarget {
  type: FieldTypeName
  settings: Record<string, unknown>
}

/** Whether a change turns translation on or off rather than changing the type. */
export function isTranslationChange(change: FieldChange): change is TranslationChange {
  return 'localized' in change
}

/** The change a job makes, to start the same conversion again. */
export function changeOf(job: ConversionJob): FieldChange {
  const { input } = job

  if (isTranslationChange(input)) {
    return input.localized
      ? { localized: true, copyToAll: input.copyToAll === true }
      : { localized: false, ...(input.fromLocale ? { fromLocale: input.fromLocale } : {}) }
  }

  return { type: input.type, settings: input.settings }
}

/** What every job of `jobs.*` has, whatever its kind. */
export interface RunnableJob {
  id: string
  state: JobState
  progress: { processed: number; total: number }
  error: string | null
}

/** Whether `jobs.run` still has batches to process. */
export function isRunning(job: Pick<RunnableJob, 'state'>): boolean {
  return job.state === 'checking' || job.state === 'converting'
}

/** Whether the job has not ended: it runs, or waits for confirmation. */
export function isActive(job: Pick<RunnableJob, 'state'>): boolean {
  return isRunning(job) || job.state === 'checked'
}

/** Progress in whole percent; a job without records to process is complete. */
export function progressPercent(job: RunnableJob): number {
  const { processed, total } = job.progress

  if (total === 0) return isRunning(job) ? 0 : 100

  return Math.min(100, Math.floor((processed / total) * 100))
}

/**
 * Runs a job batch by batch until it stops running, its last run reports an
 * error, or `stopped` says to pause (the dialog closed, or another loop
 * started). Each batch is reported to `progress`, unless the loop was
 * stopped meanwhile. Resolves to the job as last seen.
 */
export async function runJob<J extends RunnableJob>(
  job: J,
  run: (id: string) => Promise<J>,
  progress: (job: J) => void = () => {},
  stopped: () => boolean = () => false,
): Promise<J> {
  let current = job

  while (isRunning(current) && current.error === null && !stopped()) {
    current = await run(current.id)

    // A loop stopped while its request was in flight reports nothing more.
    if (stopped()) break

    progress(current)
  }

  return current
}

/**
 * Lets one job loop run at a time: `start()` stops the loop before and
 * returns the new loop's `stopped` check; `stop()` stops whichever runs.
 */
export function createLoopGuard(): { start: () => () => boolean; stop: () => void } {
  let generation = 0

  return {
    start() {
      const mine = ++generation

      return () => mine !== generation
    },
    stop() {
      generation++
    },
  }
}

/** Every record ID a report names, once each. */
export function sampleIds(report: ConversionReport): string[] {
  const tallies = [
    ...(report.records ? Object.values(report.records) : []),
    report.uniqueConflicts,
    report.invalid,
  ]
  const examples = (report.examples ?? []).map((example) => example.id)

  return [...new Set([...tallies.flatMap((tally) => tally?.samples ?? []), ...examples])]
}

/** The variants a field can be converted to, in the type picker's order. */
export function targetVariants(targets: ConversionTarget[]): FieldVariant[] {
  const variants = targets.map((target) => variantOf(target.type, target.settings))

  return variants.filter((variant, index) => variants.indexOf(variant) === index)
}

/**
 * The settings a conversion to `variant` starts with: the variant's own,
 * and what the field already has that the target uses too (options, related
 * models, a toolbar).
 */
export function initialTargetSettings(
  variant: FieldVariant,
  field: Field,
): Record<string, unknown> {
  const settings: Record<string, unknown> = { ...variant.settings }

  if ((variant.type === 'select' || variant.type === 'multiSelect') && field.settings.options) {
    settings.options = field.settings.options
  }

  if ((variant.type === 'relation' || variant.type === 'relations') && field.settings.models) {
    settings.models = field.settings.models
  }

  if (variant.type === 'longText' && longTextFormat(variant.settings) === 'html') {
    if (field.type === 'longText' && field.settings.toolbar)
      settings.toolbar = field.settings.toolbar
  }

  return settings
}

/** Whether the target has settings to choose before checking. */
export function needsSettings(variant: FieldVariant): boolean {
  return (
    ['select', 'multiSelect', 'relation', 'relations', 'slug'].includes(variant.type) ||
    (variant.type === 'longText' && longTextFormat(variant.settings) === 'html')
  )
}

/**
 * One line of a report: an outcome, its records, some of them, and the
 * examples (values before and after) of those records.
 */
export interface ReportRow {
  outcome: ValueOutcome
  count: number
  samples: string[]
  examples: MigrationExample[]
}

/**
 * The rows of a checked report, worst first, leaving out outcomes no record
 * had. Each example goes to the row whose samples hold its record.
 */
export function reportRows(report: ConversionReport): ReportRow[] {
  const records = report.records

  if (!records) return []

  const examples = report.examples ?? []

  return [...VALUE_OUTCOMES]
    .reverse()
    .map((outcome) => ({
      outcome,
      ...records[outcome],
      examples: examples.filter((example) => records[outcome].samples.includes(example.id)),
    }))
    .filter((row) => row.count > 0)
}

/**
 * What a conversion does to the values of a field, as one sentence under
 * `panel.conversion.effects`: kept as they are (`asIs`), kept when valid
 * for the target (`valid`), rewritten in a known way, or, for a conversion
 * the core does not describe (a package's), left to the check (`checked`).
 */
export type ConversionEffect =
  | 'asIs'
  | 'valid'
  | 'paragraph'
  | 'paragraphs'
  | 'oneLine'
  | 'oneLineHtml'
  | 'plainText'
  | 'toolbar'
  | 'slug'
  | 'list'
  | 'first'
  | 'dateOnly'
  | 'midnight'
  | 'rounded'
  | 'checked'

/**
 * The core's conversions by variant (`from>to`), described as the
 * converters in `src/Schema/Conversions` carry them out.
 */
const EFFECTS: Readonly<Record<string, ConversionEffect>> = {
  'singleLine>longText': 'asIs',
  'singleLine>markdown': 'asIs',
  'singleLine>html': 'paragraph',
  'singleLine>slug': 'slug',
  'singleLine>email': 'valid',
  'singleLine>url': 'valid',
  'email>singleLine': 'asIs',
  'email>url': 'valid',
  'url>singleLine': 'asIs',
  'url>email': 'valid',
  'slug>singleLine': 'asIs',
  'longText>singleLine': 'oneLine',
  'markdown>singleLine': 'oneLine',
  'html>singleLine': 'oneLineHtml',
  'longText>markdown': 'asIs',
  'markdown>longText': 'asIs',
  'longText>html': 'paragraphs',
  'html>longText': 'plainText',
  'html>html': 'toolbar',
  'select>multiSelect': 'list',
  'relation>relations': 'list',
  'multiSelect>select': 'first',
  'relations>relation': 'first',
  'dateTime>date': 'dateOnly',
  'date>dateTime': 'midnight',
  'integer>decimal': 'asIs',
  'decimal>integer': 'rounded',
}

/** What converting a field of variant `from` to variant `to` does to its values. */
export function conversionEffect(from: FieldVariant, to: FieldVariant): ConversionEffect {
  return EFFECTS[`${from.name}>${to.name}`] ?? 'checked'
}

/** A change to the schema the conversion makes, as a message key and its values. */
export interface AdjustmentMessage {
  key: string
  values: Record<string, string>
}

/**
 * What the conversion changes in the schema besides the type, as messages
 * under `panel.conversion.adjustments`. Field IDs are named by their labels
 * among `fields`.
 */
export function adjustmentMessages(
  adjustments: SchemaAdjustments | undefined,
  fields: readonly Field[],
): AdjustmentMessage[] {
  if (!adjustments) return []

  const messages: AdjustmentMessage[] = adjustments.validations.map((name) => ({
    key: 'validation',
    values: { name },
  }))

  if (adjustments.editor) messages.push({ key: 'editor', values: adjustments.editor })
  if (adjustments.default === 'cleared') messages.push({ key: 'defaultCleared', values: {} })
  if (adjustments.default === 'changed') messages.push({ key: 'defaultChanged', values: {} })
  if (adjustments.titleField) messages.push({ key: 'titleField', values: {} })

  for (const reference of adjustments.references) {
    const label = fields.find((field) => field.id === reference.field)?.label ?? reference.field
    messages.push({ key: 'reference', values: { field: label } })
  }

  return messages
}
