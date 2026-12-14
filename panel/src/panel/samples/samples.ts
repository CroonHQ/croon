import { ApiError } from '../../shared/api'
import { isContentKind } from '../schema/modelKinds'
import type { Model } from '../schema/types'

/** The most records one generate call makes, and the default; the server enforces both. */
export const MAX_SAMPLE_COUNT = 50
export const DEFAULT_SAMPLE_COUNT = 10

/**
 * `samples.list`: whether this installation makes samples, how many each
 * model holds, `published` of them with a published version, how many
 * records that would stay link to them (`linked`, of one model when its
 * samples go, of the whole list when all of them do), and how many
 * sample files the media library has and how many of them nothing uses,
 * which removing samples deletes (both 0 for someone who does not manage media).
 */
export interface SampleList {
  available: boolean
  models: { modelId: string; samples: number; published: number; edited: number; linked: number }[]
  linked: number
  assets: number
  unusedAssets: number
}

/** Why a field was left empty by `samples.generate`. */
export type UnfilledReason = 'no_assets' | 'no_records' | 'no_sample'

export interface UnfilledField {
  modelId: string
  /** The field's API name. */
  field: string
  reason: UnfilledReason
}

/** `samples.generate`: the records made, which may include those of models the new ones link to. */
export interface SampleGeneration {
  created: { id: string; modelId: string; published: boolean }[]
  unfilled: UnfilledField[]
}

/**
 * `samples.delete`: one batch of records, then of the sample files nothing
 * uses; the caller asks again while `remaining` is above zero.
 */
export interface SampleDeletion {
  deleted: number
  deletedAssets: number
  remaining: number
}

/** What one batch of `samples.keepAll` answers. */
export interface SampleConversion {
  kept: number
  remaining: number
}

/**
 * A row of the Sample content screen: a model, its sample records, how many
 * are published, and how many someone else changed since they were made,
 * which removing them would take.
 */
export interface SampleRow {
  model: Model
  samples: number
  published: number
  edited: number
  /** Records that would link to nothing without this model's samples. */
  linked: number
}

/** A count typed in the number box, as the whole number the server accepts (1 to 50). */
export function normalizeCount(value: unknown): number {
  const count = typeof value === 'number' ? Math.trunc(value) : Number.NaN

  if (!Number.isFinite(count)) return DEFAULT_SAMPLE_COUNT

  return Math.min(MAX_SAMPLE_COUNT, Math.max(1, count))
}

/** The collections and singletons, each with its sample count, in the order given. */
export function sampleRows(models: readonly Model[], list: SampleList): SampleRow[] {
  const counts = new Map(list.models.map((entry) => [entry.modelId, entry]))

  return models
    .filter((model) => isContentKind(model.kind))
    .map((model) => ({
      model,
      samples: counts.get(model.id)?.samples ?? 0,
      published: counts.get(model.id)?.published ?? 0,
      edited: counts.get(model.id)?.edited ?? 0,
      linked: counts.get(model.id)?.linked ?? 0,
    }))
}

/** Whether a row has sample records that are not published, so its count says how many are. */
export function hasUnpublishedSamples(row: SampleRow): boolean {
  return row.samples > row.published
}

/** The sample records of every row that someone else changed since they were made. */
export function editedSamples(rows: readonly SampleRow[]): number {
  return rows.reduce((sum, row) => sum + row.edited, 0)
}

/** How many sample records the site shows, across every model. */
export function publishedSamples(list: SampleList): number {
  return list.models.reduce((sum, entry) => sum + entry.published, 0)
}

/**
 * Whether the dashboard warns: samples are only made in development, so
 * published ones elsewhere are left over from it, on a site people can see.
 */
export function shouldWarnAboutSamples(list: SampleList): boolean {
  return !list.available && publishedSamples(list) > 0
}

/** The sample records of every row, for the page-wide removal. */
export function totalSamples(rows: readonly SampleRow[]): number {
  return rows.reduce((sum, row) => sum + row.samples, 0)
}

/**
 * Whether a singleton cannot be generated: its record exists, as a sample
 * or, once the server said so (`singleton_exists`), as a real one.
 */
export function singletonFilled(row: SampleRow, known: ReadonlySet<string>): boolean {
  return row.model.kind === 'singleton' && (row.samples > 0 || known.has(row.model.id))
}

/** The value of the model choice that generates in every model it offers. */
export const EVERY_MODEL = 'every'

/**
 * The models samples can be generated in, in the rows' order: those the
 * person may generate in (`allowed`: creating records, and publishing them
 * when asked to), but a singleton whose record exists.
 */
export function generatableModels(
  rows: readonly SampleRow[],
  known: ReadonlySet<string>,
  allowed: (model: Model) => boolean,
): Model[] {
  return rows
    .filter((row) => !singletonFilled(row, known) && allowed(row.model))
    .map((row) => row.model)
}

/** The models a choice of the generate form stands for: all of them, the one chosen, or none once it is gone. */
export function generateTargets(models: readonly Model[], choice: string): Model[] {
  return choice === EVERY_MODEL ? [...models] : models.filter((model) => model.id === choice)
}

/** What generating in several models made, and where it stopped. */
export interface SampleRun {
  created: SampleGeneration['created']
  unfilled: UnfilledField[]
  /** Singletons the server said already have their record (`singleton_exists`), which were passed over. */
  filled: string[]
  /** The model whose call failed, which ended the run, with its error; null when every call ran. */
  failure: { model: Model; error: unknown } | null
}

/**
 * Generates in each model in turn, one `samples.generate` call each, and
 * adds up what they made. A singleton whose record already exists is passed
 * over, as the list cannot know about a real one; any other refusal stops
 * the run, since most (development only, permissions, a conversion under
 * way) would refuse every model after it as well.
 */
export async function generateSamples(
  models: readonly Model[],
  generate: (model: Model) => Promise<SampleGeneration>,
): Promise<SampleRun> {
  const run: SampleRun = { created: [], unfilled: [], filled: [], failure: null }

  for (const model of models) {
    try {
      const result = await generate(model)
      run.created.push(...result.created)
      run.unfilled.push(...result.unfilled)
    } catch (error) {
      const problem = sampleProblem(error)

      if (problem.kind === 'reason' && problem.reason === 'singleton_exists') {
        run.filled.push(model.id)
        continue
      }

      run.failure = { model, error }

      return run
    }
  }

  return run
}

/** The input of `samples.generate`; a singleton gets no count, the server makes its one record. */
export function generateInput(
  model: Pick<Model, 'id' | 'kind'>,
  count: number,
  publish: boolean,
): { modelId: string; count?: number; publish: boolean } {
  return model.kind === 'singleton'
    ? { modelId: model.id, publish }
    : { modelId: model.id, count: normalizeCount(count), publish }
}

/** How many records a generate call made, and how many of them are in models other than the chosen one. */
export function createdCounts(
  generation: SampleGeneration,
  modelId: string,
): { total: number; others: number } {
  const total = generation.created.length

  return { total, others: generation.created.filter((record) => record.modelId !== modelId).length }
}

/** The fields a generate call left empty, each with the label of its model (a block model too). */
export function unfilledLines(
  unfilled: readonly UnfilledField[],
  modelById: (id: string) => Pick<Model, 'label'> | null | undefined,
): { key: string; model: string; field: string; reason: UnfilledReason }[] {
  return unfilled.map((entry) => ({
    key: `${entry.modelId}.${entry.field}`,
    model: modelById(entry.modelId)?.label ?? entry.modelId,
    field: entry.field,
    reason: entry.reason,
  }))
}

/** Why an operation of the screen was refused: a reason the server names, invalid fields, or neither. */
export type SampleProblem =
  | { kind: 'reason'; reason: string }
  | { kind: 'fields'; errors: [field: string, code: string][] }
  | { kind: 'unexpected' }

/** What `error` says went wrong, for the screen to put in words. */
export function sampleProblem(error: unknown): SampleProblem {
  if (!(error instanceof ApiError)) return { kind: 'unexpected' }

  if (error.status === 422 && Object.keys(error.errors).length > 0) {
    return { kind: 'fields', errors: Object.entries(error.errors) }
  }

  return error.reason ? { kind: 'reason', reason: error.reason } : { kind: 'unexpected' }
}

/**
 * Removes the sample records of `modelId` (every model's when null), and
 * the sample files nothing uses then, one batch at a time as the server
 * limits each call, until none remain. Returns how many records and files
 * it removed; stops if a batch removes nothing, so something that cannot go
 * never keeps the loop running.
 */
export async function removeSamples(
  modelId: string | null,
  remove: (input: { modelId?: string }) => Promise<SampleDeletion>,
): Promise<{ records: number; assets: number }> {
  const removed = { records: 0, assets: 0 }

  for (;;) {
    const batch = await remove(modelId === null ? {} : { modelId })
    removed.records += batch.deleted
    removed.assets += batch.deletedAssets

    if (batch.remaining === 0 || batch.deleted + batch.deletedAssets === 0) return removed
  }
}

/**
 * Turns the sample records of `modelId` (every model's when null) into real
 * content, one batch at a time as the server limits each call, until none
 * remain. Returns how many it converted; stops if a batch converts nothing,
 * so a record that cannot change never keeps the loop running.
 */
export async function convertSamples(
  modelId: string | null,
  convert: (input: { modelId?: string }) => Promise<SampleConversion>,
): Promise<number> {
  let converted = 0

  for (;;) {
    const batch = await convert(modelId === null ? {} : { modelId })
    converted += batch.kept

    if (batch.remaining === 0 || batch.kept === 0) return converted
  }
}

/** A field of one of the person's own models that links to a model of the example project. */
export interface ExampleBlocker {
  modelId: string
  model: string
  field: string
}

/**
 * `example.get`: whether the installation still has the example project
 * it may have started with, what removing it takes (its models with their
 * records, the records that are no longer samples or are samples someone
 * else edited, and its images in the media library), and what keeps it from
 * going: fields that link to it, or locked schema editing.
 */
export interface ExampleStatus {
  installed: boolean
  models: { id: string; apiKey: string; label: string; kind: Model['kind']; records: number }[]
  records: number
  changed: number
  edited: number
  assets: number
  blockedBy: ExampleBlocker[]
  locked: boolean
  /** Whether this person may remove it: they manage all content and the media library too. */
  allowed: boolean
}

/**
 * `example.remove`: one batch of records; the models, the images and the
 * note go with the last (`done`), which also counts them.
 */
export interface ExampleDeletion {
  deleted: number
  remaining: number
  models: number
  deletedAssets: number
  done: boolean
}

/** Whether the example project may be removed now: the person may, schema editing is open, and no field of theirs links to it. */
export function canRemoveExample(status: ExampleStatus): boolean {
  return status.allowed && !status.locked && status.blockedBy.length === 0
}

/** Whether removing it asks to type the project's name: records that someone wrote, changed, or edited go with it. */
export function exampleNeedsName(status: ExampleStatus): boolean {
  return status.changed + status.edited > 0
}

/** The fields that keep the example project from being removed, one line each as "Model › field". */
export function exampleBlockers(
  status: ExampleStatus,
): { key: string; model: string; field: string }[] {
  return status.blockedBy.map((blocker) => ({
    key: `${blocker.modelId}.${blocker.field}`,
    model: blocker.model,
    field: blocker.field,
  }))
}

/** The labels of the example's models as a sentence list ("A, B, and C"), in the language given. */
export function listLabels(labels: readonly string[], locale: string): string {
  return new Intl.ListFormat(locale, { style: 'long', type: 'conjunction' }).format(labels)
}

/**
 * Removes the example project, one batch at a time as the server limits
 * each call, until it says it is done. `name` is the project's name, which
 * the server asks for while records that are not samples go (null sends
 * none). Returns how many models, records and images went; stops if a batch
 * removes nothing and is not the last, so a project that cannot go never
 * keeps the loop running, and says so with `done: false`.
 */
export async function removeExample(
  name: string | null,
  remove: (input: { confirm?: string }) => Promise<ExampleDeletion>,
): Promise<{ models: number; records: number; assets: number; done: boolean }> {
  const removed = { models: 0, records: 0, assets: 0, done: false }

  for (;;) {
    const batch = await remove(name === null ? {} : { confirm: name })
    removed.models += batch.models
    removed.records += batch.deleted
    removed.assets += batch.deletedAssets
    removed.done = batch.done

    if (batch.done || batch.deleted === 0) return removed
  }
}
