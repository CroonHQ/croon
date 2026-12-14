import { config } from '../../shared/config'
import { DEFAULT_PROJECT_NAME } from '../project/useProject'
import { groupChanges, type SchemaChange } from '../schema/schemaChanges'
import type { ModelKind } from '../schema/types'

/** The kinds of export package (see https://croon.dev/docs/packages). */
export type PackageType = 'project' | 'content' | 'complete'

/** Every type, in the order the export form offers them. */
export const PACKAGE_TYPES: readonly PackageType[] = ['project', 'content', 'complete']

/** What an import can take from a package. */
export type PackagePart = 'project' | 'content' | 'people' | 'secrets'

/** The installation a package comes from. */
export interface PackageOrigin {
  installationId: string
  name: string
  environment: string
}

/**
 * The name of the project a package comes from, or null when it has none
 * of its own: the default name says nothing about where it was made.
 */
export function originName(origin: PackageOrigin): string | null {
  return origin.name === '' || origin.name === DEFAULT_PROJECT_NAME ? null : origin.name
}

/** A package in the list, exported here or uploaded (`packages.list`). */
export interface Package {
  file: string
  packageId: string
  type: PackageType
  source: 'export' | 'upload'
  /** ISO 8601, UTC: when it was made. */
  createdAt: string
  /** ISO 8601, UTC: when it was added here; the list's order. */
  addedAt: string
  croonVersion: string
  origin: PackageOrigin
  bytes: number
  contains: Partial<
    Record<'project' | 'content' | 'media' | 'personalData' | 'users' | 'secrets', boolean>
  >
  counts: Record<string, number>
  /** The version of the Croon release it carries to install a new server from, or null. */
  release: string | null
}

/** The records of one model in a preview, by UUID. */
export interface ModelPreview {
  id: string
  apiKey: string
  /** Its name here; null when this installation lacks the model. */
  label: string | null
  records: number
  new: number
  updated: number
  /** Records here that already are the package's: importing leaves them as they are. */
  unchanged: number
  missing: boolean
  missingFields: string[]
  invalid: number
  /** A singleton whose record here, under another ID, the package's replaces. */
  replacesSingleton: boolean
}

/** An import of the same package recorded before. */
export interface EarlierImport {
  parts: PackagePart[]
  environment: string
  actor: { type: string; id: string; name: string }
  importedAt: string
}

/** Schema files a project import adds, changes, and removes, by path under `schema/`. */
export interface SchemaFiles {
  added: string[]
  changed: string[]
  removed: string[]
}

/** What importing a package would change (`report.preview` of an inspection). */
export interface PackagePreview {
  parts: PackagePart[]
  environment: string
  /** The project's name, to type before importing data into production; null elsewhere. */
  confirmation: string | null
  sameSchema: boolean
  project: {
    files: SchemaFiles
    valid: boolean
    /** Whether its changes could not be applied here: a migration is missing or cannot run. */
    blocked?: boolean
    changes: SchemaChange[]
    /** Records of each model the changes remove, by its ID; missing in an older inspection. */
    removedRecords?: Record<string, number>
    settings: string[]
    /** Why the settings are not imported (`admins_only`); null when they are. */
    settingsUnavailable: string | null
    pending: boolean
  } | null
  content: {
    models: ModelPreview[]
    excluded: { id: string; apiKey: string }[]
    assets: {
      total: number
      new: number
      updated: number
      unchanged: number
      missingFiles: number
    }
    folders: number
    media: boolean
    personalData: boolean
  } | null
  people: { users: number; roles: number } | null
  secrets: { webhooks: number; tokens: number } | null
  imports: EarlierImport[]
}

/** A model the package's structure adds, changes, or removes, as the preview names it. */
export interface ModelChange {
  id: string
  label: string
  /** A block model has no records of its own, and a form's are its submissions. */
  kind: ModelKind
  /** How many records go with it, for one removed; null when there is no such count. */
  records: number | null
  /** How many changes it gets. */
  changes: number
  /** The fields it loses, with their values. */
  removedFields: string[]
  /** Whether a change of it needs a migration the package does not carry. */
  blocked: boolean
}

/** What a package's structure does here, by model, with the changes of no model apart. */
export interface StructureChanges {
  removed: ModelChange[]
  changed: ModelChange[]
  added: ModelChange[]
  /** Changes to the languages, the menu, and the order of models. */
  other: SchemaChange[]
}

/** The changes of a package's structure as the preview shows them: which models go, change, and come. */
export function structureChanges(
  project: Pick<NonNullable<PackagePreview['project']>, 'changes' | 'removedRecords'>,
): StructureChanges {
  const result: StructureChanges = { removed: [], changed: [], added: [], other: [] }

  for (const group of groupChanges(project.changes)) {
    if (!group.model) {
      result.other.push(...group.changes)
      continue
    }

    const kinds = group.changes.map((change) => change.kind)
    const list = kinds.includes('model.removed')
      ? result.removed
      : kinds.includes('model.added')
        ? result.added
        : result.changed

    list.push({
      id: group.model.id,
      label: group.model.label || group.model.apiKey,
      kind: group.model.kind,
      records: project.removedRecords?.[group.model.id] ?? null,
      changes: group.changes.length,
      removedFields: group.changes.flatMap((change) =>
        change.kind === 'field.removed' && change.field
          ? [change.field.label || change.field.apiKey]
          : [],
      ),
      blocked: group.changes.some((change) => change.needsMigration && !change.covered),
    })
  }

  return result
}

/** What an import did, by part (`report.result`). */
export interface ImportResult {
  project?: {
    /**
     * The schema files the import wrote and removed; a count of the files
     * written in an import started before Croon listed them.
     */
    files: SchemaFiles | number
    settings: boolean
    /** The package's project settings were left out: only admins import them. */
    settingsSkipped: boolean
  }
  content?: {
    folders?: { created: number; updated: number }
    assets?: Partial<Record<'created' | 'updated' | 'unchanged' | 'no_file' | 'refused', number>>
    records?: Record<string, { created: number; updated: number; unchanged: number }>
  }
  people?: {
    users: { created: number; updated: number; skipped: { email: string; reason: string }[] }
    roles: { created: number; updated: number }
  }
  secrets?: { webhooks: number; mail: boolean; apiTokens: number; contentTokens: number }
}

/** An export (`packages.create`), or an inspection and import (`packages.import`). */
export interface PackageJob {
  id: string
  kind: 'packages.create' | 'packages.import'
  state: 'checking' | 'checked' | 'converting' | 'done' | 'cancelled' | 'failed'
  progress: { processed: number; total: number }
  report: {
    file: string
    stage?: string
    package?: Package
    preview?: PackagePreview
    problems?: { path: string; problem: string }[]
    problemCount?: number
    parts?: PackagePart[]
    result?: ImportResult
  }
  /** Why the last batch could not go on, or why the job failed. */
  error: string | null
}

/** What `packages.list` answers. */
export interface PackageList {
  packages: Package[]
  export: PackageJob | null
  import: PackageJob | null
  keep: number
  freeBytes: number | null
  /** Whether this server can protect complete packages and seal people and secrets. */
  encryption: boolean
  /** Where the single-file installer is downloaded, to install a package that carries Croon. */
  installer: string | null
}

/** What the export form chooses. */
export interface ExportChoice {
  type: PackageType
  media: boolean
  personalData: boolean
  users: boolean
  secrets: boolean
  /** Whether a complete package carries the Croon release, to install a new server from it. */
  release: boolean
  password: string
  repeat: string
}

/** The shortest package password, as the server checks it. */
export const PASSWORD_MIN_LENGTH = 10

/**
 * What decides which packages someone handles: their permissions and
 * content scope (`null` for every model, or every language), as the
 * session's actor holds them.
 */
export interface PackageAccess {
  readonly permissions: readonly string[]
  readonly scope: {
    readonly models: readonly unknown[] | null
    readonly locales: readonly string[] | null
  }
}

/**
 * Whether someone makes and imports packages of `type`, as the server
 * checks it: a project package with `schema.manage`; a content package
 * also with `content.manage` and `media.manage` over every model and
 * language; a complete package with `project.manage` (admins).
 */
export function handlesType(type: PackageType, access: PackageAccess): boolean {
  const has = (permission: string): boolean => access.permissions.includes(permission)

  if (type === 'complete') return has('project.manage')
  if (type === 'project') return has('schema.manage')

  return (
    has('schema.manage') &&
    has('content.manage') &&
    has('media.manage') &&
    access.scope.models === null &&
    access.scope.locales === null
  )
}

/** The types someone may make, in the export form's order. */
export function packageTypesFor(access: PackageAccess): PackageType[] {
  return PACKAGE_TYPES.filter((type) => handlesType(type, access))
}

/** Whether `packages.run` still has batches to process. */
export function isRunning(job: PackageJob): boolean {
  return job.state === 'converting' || job.state === 'checking'
}

/** Progress in whole percent; null before the job knows how much there is. */
export function progressPercent(job: PackageJob): number | null {
  const { processed, total } = job.progress

  if (total === 0) return isRunning(job) ? null : 100

  return Math.min(100, Math.floor((processed / total) * 100))
}

/**
 * Whether the export needs a password: a complete package always has one,
 * asked for to install from it and sealing its people and secrets.
 */
export function exportNeedsPassword(choice: ExportChoice): boolean {
  return choice.type === 'complete'
}

/**
 * What is wrong with the export's password, as a key under
 * `panel.packages.passwordErrors`, or null when it may go.
 */
export function passwordProblem(choice: ExportChoice): 'tooShort' | 'mismatch' | null {
  if (!exportNeedsPassword(choice)) return null
  // Counted by code points, as the server counts characters.
  if ([...choice.password].length < PASSWORD_MIN_LENGTH) return 'tooShort'

  return choice.password === choice.repeat ? null : 'mismatch'
}

/**
 * The password problem to show next to the form: none while the field it
 * concerns is still empty, so a fresh or just-reset form shows no error.
 */
export function visiblePasswordProblem(choice: ExportChoice): 'tooShort' | 'mismatch' | null {
  const problem = passwordProblem(choice)

  if (problem === 'tooShort' && choice.password === '') return null
  if (problem === 'mismatch' && choice.repeat === '') return null

  return problem
}

/** The input of `packages.create` for what the form chose. */
export function exportInput(choice: ExportChoice): Record<string, unknown> {
  const content = choice.type !== 'project'

  return {
    type: choice.type,
    ...(content ? { media: choice.media, personalData: choice.personalData } : {}),
    ...(choice.type === 'complete'
      ? {
          users: choice.users,
          secrets: choice.secrets,
          release: choice.release,
          password: choice.password,
        }
      : {}),
  }
}

/** Whether the import would take people or secrets, which need the package's password. */
export function needsPassword(parts: readonly PackagePart[]): boolean {
  return parts.includes('people') || parts.includes('secrets')
}

/**
 * Whether the project's name must be typed: in production, before any
 * part that writes data (anything but the project's files and settings).
 */
export function needsConfirmation(preview: PackagePreview, parts: readonly PackagePart[]): boolean {
  return preview.confirmation !== null && parts.some((part) => part !== 'project')
}

/** The models whose records this installation's applied schema does not accept. */
export function mismatchedModels(preview: PackagePreview): ModelPreview[] {
  return (preview.content?.models ?? []).filter(
    (model) => model.missing || model.missingFields.length > 0 || model.invalid > 0,
  )
}

/** The parts of the package already imported here, from the registry. */
export function importedParts(preview: PackagePreview): PackagePart[] {
  return [...new Set(preview.imports.flatMap((entry) => entry.parts))]
}

/**
 * The parts an import starts with: every one the package has, but
 * content the schema refuses, the project's files while changes are
 * pending here, and a structure that could not be applied, which is
 * imported only by choice.
 */
export function defaultParts(preview: PackagePreview): PackagePart[] {
  return preview.parts.filter((part) => {
    if (part === 'content') return mismatchedModels(preview).length === 0
    if (part === 'project') {
      return preview.project?.pending !== true && preview.project?.blocked !== true
    }

    return true
  })
}

/**
 * Records and assets an import wrote, those it found already as the
 * package has them, and those it left out, summed over models.
 */
export function contentTotals(result: ImportResult): {
  records: { created: number; updated: number; unchanged: number }
  assets: { created: number; updated: number; unchanged: number; skipped: number }
} {
  const models = Object.values(result.content?.records ?? {})
  const assets = result.content?.assets ?? {}

  return {
    records: {
      created: models.reduce((sum, model) => sum + model.created, 0),
      updated: models.reduce((sum, model) => sum + model.updated, 0),
      unchanged: models.reduce((sum, model) => sum + model.unchanged, 0),
    },
    assets: {
      created: assets.created ?? 0,
      updated: assets.updated ?? 0,
      unchanged: assets.unchanged ?? 0,
      skipped: (assets.no_file ?? 0) + (assets.refused ?? 0),
    },
  }
}

/**
 * The schema files a project import added, changed, and removed, or null
 * when it took no project part or its report does not list them (an import
 * started before Croon listed them).
 */
export function writtenFiles(result: ImportResult): SchemaFiles | null {
  const files = result.project?.files

  return typeof files === 'object' &&
    Array.isArray(files.added) &&
    Array.isArray(files.changed) &&
    Array.isArray(files.removed)
    ? files
    : null
}

/**
 * Whether a project import left changes waiting in Schema › Changes: it
 * wrote or removed a schema file (one whose report does not list them is
 * taken to have, as it rewrote every file).
 */
export function leavesChanges(result: ImportResult): boolean {
  if (!result.project) return false

  const files = writtenFiles(result)

  return files === null || files.added.length + files.changed.length + files.removed.length > 0
}

/** A figure of an import's outcome; a null count is a yes with no number. */
export interface ResultFigure {
  key: string
  count: number | null
}

/** An imported part's outcome, as figures under `panel.packages.results.<part>`. */
export interface ResultRow {
  part: 'project' | 'records' | 'assets' | 'people' | 'secrets'
  figures: ResultFigure[]
}

/** The import's outcome, a row per part it brought. */
export function resultRows(result: ImportResult): ResultRow[] {
  const rows: ResultRow[] = []

  if (result.project) {
    const files = writtenFiles(result)
    rows.push({
      part: 'project',
      figures: files
        ? [
            { key: 'added', count: files.added.length },
            { key: 'changed', count: files.changed.length },
            { key: 'removed', count: files.removed.length },
          ]
        : [],
    })
  }

  if (result.content) {
    const { records, assets } = contentTotals(result)
    rows.push({
      part: 'records',
      figures: [
        { key: 'created', count: records.created },
        { key: 'updated', count: records.updated },
        { key: 'unchanged', count: records.unchanged },
      ],
    })
    rows.push({
      part: 'assets',
      figures: [
        { key: 'created', count: assets.created },
        { key: 'updated', count: assets.updated },
        { key: 'unchanged', count: assets.unchanged },
        { key: 'skipped', count: assets.skipped },
      ],
    })
  }

  if (result.people) {
    const { created, updated, skipped } = result.people.users
    rows.push({
      part: 'people',
      figures: [
        { key: 'created', count: created },
        { key: 'updated', count: updated },
        { key: 'skipped', count: skipped.length },
      ],
    })
  }

  if (result.secrets) {
    const { webhooks, apiTokens, contentTokens, mail } = result.secrets
    rows.push({
      part: 'secrets',
      figures: [
        { key: 'webhooks', count: webhooks },
        { key: 'tokens', count: apiTokens + contentTokens },
        ...(mail ? [{ key: 'mail', count: null }] : []),
      ],
    })
  }

  return rows
}

/** Where a package downloads from: the panel's session, never a token. */
export function downloadUrl(file: string): string {
  return `${config.apiBase}/admin/packages/${encodeURIComponent(file)}`
}

/**
 * Runs a job batch by batch until it stops running, its last run reports
 * an error, or `stopped` says to pause (the page closed). Each batch is
 * reported to `progress`, unless the loop was stopped meanwhile. Resolves
 * to the job as last seen.
 */
export async function runPackageJob(
  job: PackageJob,
  run: (id: string) => Promise<PackageJob>,
  progress: (job: PackageJob) => void,
  stopped: () => boolean,
): Promise<PackageJob> {
  let current = job

  while (isRunning(current) && current.error === null && !stopped()) {
    current = await run(current.id)

    if (stopped()) break

    progress(current)
  }

  return current
}
