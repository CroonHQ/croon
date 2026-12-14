import { describe, expect, it, vi } from 'vitest'
import {
  contentTotals,
  defaultParts,
  downloadUrl,
  exportInput,
  handlesType,
  importedParts,
  isRunning,
  leavesChanges,
  mismatchedModels,
  needsConfirmation,
  needsPassword,
  originName,
  packageTypesFor,
  passwordProblem,
  progressPercent,
  resultRows,
  runPackageJob,
  structureChanges,
  visiblePasswordProblem,
  writtenFiles,
  type ExportChoice,
  type ModelPreview,
  type PackageJob,
  type PackagePreview,
  type SchemaFiles,
} from './packages'
import type { SchemaChange, SchemaChangeKind } from '../schema/schemaChanges'

const choice = (overrides: Partial<ExportChoice> = {}): ExportChoice => ({
  type: 'content',
  media: true,
  personalData: false,
  users: false,
  secrets: false,
  release: true,
  password: '',
  repeat: '',
  ...overrides,
})

const job = (overrides: Partial<PackageJob> = {}): PackageJob => ({
  id: 'job',
  kind: 'packages.create',
  state: 'converting',
  progress: { processed: 0, total: 0 },
  report: { file: 'package.zip' },
  error: null,
  ...overrides,
})

const model = (overrides: Partial<ModelPreview> = {}): ModelPreview => ({
  id: 'm_aaaaaaaaaaaa',
  apiKey: 'news',
  label: 'News',
  records: 2,
  new: 1,
  updated: 1,
  unchanged: 0,
  missing: false,
  missingFields: [],
  invalid: 0,
  replacesSingleton: false,
  ...overrides,
})

const PROJECT: NonNullable<PackagePreview['project']> = {
  files: { added: [], changed: [], removed: [] },
  valid: true,
  changes: [],
  settings: [],
  settingsUnavailable: null,
  pending: false,
}

const CONTENT: NonNullable<PackagePreview['content']> = {
  models: [model()],
  excluded: [],
  assets: { total: 0, new: 0, updated: 0, unchanged: 0, missingFiles: 0 },
  folders: 0,
  media: true,
  personalData: false,
}

const preview = (overrides: Partial<PackagePreview> = {}): PackagePreview => ({
  parts: ['project', 'content', 'people', 'secrets'],
  environment: 'development',
  confirmation: null,
  sameSchema: true,
  project: PROJECT,
  content: CONTENT,
  people: { users: 1, roles: 0 },
  secrets: { webhooks: 0, tokens: 0 },
  imports: [],
  ...overrides,
})

describe('packages', () => {
  it('builds the export input for each type, with the password and the release for a complete package', () => {
    expect(exportInput(choice({ type: 'project', media: true }))).toEqual({ type: 'project' })
    expect(exportInput(choice({ media: false, personalData: true }))).toEqual({
      type: 'content',
      media: false,
      personalData: true,
    })
    expect(
      exportInput(choice({ type: 'complete', users: true, password: 'p', repeat: 'p' })),
    ).toEqual({
      type: 'complete',
      media: true,
      personalData: false,
      users: true,
      secrets: false,
      release: true,
      password: 'p',
    })
    expect(exportInput(choice({ users: true, password: 'p' }))).not.toHaveProperty('password')
    expect(exportInput(choice({ type: 'complete', release: false, password: 'p' }))).toMatchObject({
      users: false,
      release: false,
      password: 'p',
    })
  })

  it('asks for a long enough password, typed twice, for every complete package', () => {
    expect(passwordProblem(choice())).toBeNull()
    expect(passwordProblem(choice({ type: 'complete' }))).toBe('tooShort')
    expect(
      passwordProblem(
        choice({ type: 'complete', secrets: true, password: 'short', repeat: 'short' }),
      ),
    ).toBe('tooShort')
    expect(
      passwordProblem(
        choice({
          type: 'complete',
          secrets: true,
          password: 'a long password',
          repeat: 'a long passw0rd',
        }),
      ),
    ).toBe('mismatch')
    expect(
      passwordProblem(
        choice({
          type: 'complete',
          users: true,
          password: 'a long password',
          repeat: 'a long password',
        }),
      ),
    ).toBeNull()
  })

  it('shows no password error while the field it concerns is empty', () => {
    const sealed = { type: 'complete', secrets: true } as const

    expect(visiblePasswordProblem(choice({ ...sealed, password: '', repeat: '' }))).toBeNull()
    expect(visiblePasswordProblem(choice({ ...sealed, password: 'short', repeat: '' }))).toBe(
      'tooShort',
    )
    expect(
      visiblePasswordProblem(choice({ ...sealed, password: 'a long password', repeat: '' })),
    ).toBeNull()
    expect(
      visiblePasswordProblem(choice({ ...sealed, password: 'a long password', repeat: 'a' })),
    ).toBe('mismatch')
  })

  it('counts the password by characters, as the server does', () => {
    const emoji = '🔑'.repeat(9)

    expect(emoji.length).toBe(18)
    expect(
      passwordProblem(choice({ type: 'complete', users: true, password: emoji, repeat: emoji })),
    ).toBe('tooShort')
  })

  it('tells which parts need the password and the typed confirmation', () => {
    expect(needsPassword(['project', 'content'])).toBe(false)
    expect(needsPassword(['secrets'])).toBe(true)
    expect(needsConfirmation(preview(), ['content'])).toBe(false)
    expect(needsConfirmation(preview({ confirmation: 'Revista' }), ['project'])).toBe(false)
    expect(needsConfirmation(preview({ confirmation: 'Revista' }), ['project', 'people'])).toBe(
      true,
    )
  })

  it('tells which models a structure deletes, changes, and adds, and the rest apart', () => {
    const change = (
      kind: SchemaChangeKind,
      id: string | null,
      modelKind: 'collection' | 'block' = 'collection',
    ): SchemaChange => ({
      kind,
      touchesData: false,
      needsMigration: false,
      covered: false,
      migration: null,
      model: id ? { id, apiKey: id, label: id.toUpperCase(), kind: modelKind } : null,
      field: null,
      locale: null,
      details: [],
    })
    const structure = structureChanges({
      changes: [
        { ...change('model.removed', 'clients'), needsMigration: true },
        change('model.removed', 'gallery', 'block'),
        change('field.added', 'news'),
        {
          ...change('field.removed', 'news'),
          field: { id: 'f', apiKey: 'body', label: 'Body', type: 'longText' },
        },
        change('model.added', 'contact'),
        change('navigation.changed', null),
      ],
      removedRecords: { clients: 8 },
    })

    expect(structure.removed).toEqual([
      {
        id: 'clients',
        label: 'CLIENTS',
        kind: 'collection',
        records: 8,
        changes: 1,
        removedFields: [],
        blocked: true,
      },
      {
        id: 'gallery',
        label: 'GALLERY',
        kind: 'block',
        records: null,
        changes: 1,
        removedFields: [],
        blocked: false,
      },
    ])
    expect(structure.changed).toMatchObject([{ id: 'news', changes: 2, removedFields: ['Body'] }])
    expect(structure.added).toMatchObject([{ id: 'contact' }])
    expect(structure.other.map((item) => item.kind)).toEqual(['navigation.changed'])
  })

  it('leaves a structure that could not be applied here out of the start', () => {
    expect(defaultParts(preview({ project: { ...PROJECT, blocked: true } }))).not.toContain(
      'project',
    )
  })

  it('starts with the parts that can go, and names the models the schema refuses', () => {
    const refused = model({ apiKey: 'event', missing: true })
    const mismatch = preview({
      content: {
        ...CONTENT,
        models: [model(), refused, model({ apiKey: 'faq', missingFields: ['f_x'] })],
      },
      project: { ...PROJECT, pending: true },
    })

    expect(defaultParts(preview())).toEqual(['project', 'content', 'people', 'secrets'])
    expect(mismatchedModels(mismatch).map((entry) => entry.apiKey)).toEqual(['event', 'faq'])
    expect(defaultParts(mismatch)).toEqual(['people', 'secrets'])
  })

  it('collects the parts imported before', () => {
    const actor = { type: 'user', id: 'u', name: 'Ada' }
    const imports = [
      {
        parts: ['project' as const],
        environment: 'development',
        actor,
        importedAt: '2026-11-22T10:00:00Z',
      },
      {
        parts: ['project' as const, 'content' as const],
        environment: 'development',
        actor,
        importedAt: '2026-11-22T11:00:00Z',
      },
    ]

    expect(importedParts(preview({ imports }))).toEqual(['project', 'content'])
  })

  it('reports progress, unknown while a job does not know its size', () => {
    expect(isRunning(job({ state: 'checking' }))).toBe(true)
    expect(isRunning(job({ state: 'checked' }))).toBe(false)
    expect(progressPercent(job())).toBeNull()
    expect(progressPercent(job({ state: 'done' }))).toBe(100)
    expect(progressPercent(job({ progress: { processed: 1, total: 3 } }))).toBe(33)
  })

  it('sums what an import wrote, and what it found unchanged, over its models', () => {
    expect(
      contentTotals({
        content: {
          assets: { created: 2, unchanged: 5, refused: 1, no_file: 3 },
          records: {
            news: { created: 1, updated: 2, unchanged: 3 },
            category: { created: 4, updated: 0, unchanged: 1 },
          },
        },
      }),
    ).toEqual({
      records: { created: 5, updated: 2, unchanged: 4 },
      assets: { created: 2, updated: 0, unchanged: 5, skipped: 4 },
    })
    expect(contentTotals({})).toEqual({
      records: { created: 0, updated: 0, unchanged: 0 },
      assets: { created: 0, updated: 0, unchanged: 0, skipped: 0 },
    })
  })

  it('tells which schema files a project import wrote, and whether it left changes to apply', () => {
    const project = (files: SchemaFiles | number) => ({
      project: { files, settings: false, settingsSkipped: false },
    })
    const none = { added: [], changed: [], removed: [] }

    expect(writtenFiles(project({ ...none, changed: ['models/news.json'] }))).toEqual({
      ...none,
      changed: ['models/news.json'],
    })
    expect(leavesChanges(project({ ...none, removed: ['models/old.json'] }))).toBe(true)
    expect(leavesChanges(project(none))).toBe(false)
    expect(leavesChanges({})).toBe(false)
    // An import started before the files were listed reports a count: it rewrote them all.
    expect(writtenFiles(project(4))).toBeNull()
    expect(leavesChanges(project(4))).toBe(true)
    expect(resultRows(project(4))).toEqual([{ part: 'project', figures: [] }])
  })

  it('names the project a package comes from only when it has a name of its own', () => {
    const origin = { installationId: 'i', name: 'Revista', environment: 'development' }

    expect(originName(origin)).toBe('Revista')
    expect(originName({ ...origin, name: 'Croon' })).toBeNull()
    expect(originName({ ...origin, name: '' })).toBeNull()
  })

  it('lays out an import outcome as a row per part', () => {
    expect(
      resultRows({
        project: {
          files: {
            added: ['models/a.json'],
            changed: ['models/b.json', 'project.json'],
            removed: [],
          },
          settings: true,
          settingsSkipped: false,
        },
        content: {
          assets: { updated: 1, unchanged: 2 },
          records: { news: { created: 0, updated: 6, unchanged: 3 } },
        },
        people: {
          users: { created: 0, updated: 2, skipped: [{ email: 'a@example.com', reason: 'same' }] },
          roles: { created: 0, updated: 0 },
        },
        secrets: { webhooks: 1, mail: true, apiTokens: 2, contentTokens: 1 },
      }),
    ).toEqual([
      {
        part: 'project',
        figures: [
          { key: 'added', count: 1 },
          { key: 'changed', count: 2 },
          { key: 'removed', count: 0 },
        ],
      },
      {
        part: 'records',
        figures: [
          { key: 'created', count: 0 },
          { key: 'updated', count: 6 },
          { key: 'unchanged', count: 3 },
        ],
      },
      {
        part: 'assets',
        figures: [
          { key: 'created', count: 0 },
          { key: 'updated', count: 1 },
          { key: 'unchanged', count: 2 },
          { key: 'skipped', count: 0 },
        ],
      },
      {
        part: 'people',
        figures: [
          { key: 'created', count: 0 },
          { key: 'updated', count: 2 },
          { key: 'skipped', count: 1 },
        ],
      },
      {
        part: 'secrets',
        figures: [
          { key: 'webhooks', count: 1 },
          { key: 'tokens', count: 3 },
          { key: 'mail', count: null },
        ],
      },
    ])
    expect(
      resultRows({ secrets: { webhooks: 0, mail: false, apiTokens: 0, contentTokens: 0 } })[0]
        ?.figures,
    ).toEqual([
      { key: 'webhooks', count: 0 },
      { key: 'tokens', count: 0 },
    ])
  })

  it('offers each person the types they may make, as the server checks them', () => {
    const everything = { models: null, locales: null }
    const admin = {
      permissions: ['schema.manage', 'content.manage', 'media.manage', 'project.manage'],
      scope: everything,
    }
    const developer = {
      permissions: ['schema.manage', 'content.manage', 'media.manage'],
      scope: everything,
    }

    expect(packageTypesFor(admin)).toEqual(['project', 'content', 'complete'])
    expect(packageTypesFor(developer)).toEqual(['project', 'content'])
    expect(packageTypesFor({ ...developer, permissions: ['schema.manage'] })).toEqual(['project'])
    expect(
      packageTypesFor({
        ...developer,
        scope: { models: [{ modelId: 'news', actions: ['read'] }], locales: null },
      }),
    ).toEqual(['project'])
    expect(handlesType('content', { ...developer, scope: { models: null, locales: ['ca'] } })).toBe(
      false,
    )
    expect(
      packageTypesFor({ permissions: ['content.manage', 'media.manage'], scope: everything }),
    ).toEqual([])
    expect(handlesType('complete', { permissions: ['project.manage'], scope: everything })).toBe(
      true,
    )
  })

  it('downloads through the panel session', () => {
    expect(downloadUrl('package-20261122-100000-abcdef.zip')).toBe(
      '/api/admin/packages/package-20261122-100000-abcdef.zip',
    )
  })

  it('runs a job until it stops, reporting each batch, and pauses when stopped', async () => {
    const run = vi
      .fn<(id: string) => Promise<PackageJob>>()
      .mockResolvedValueOnce(job({ progress: { processed: 1, total: 2 } }))
      .mockResolvedValueOnce(job({ state: 'done' }))
    const seen: PackageJob[] = []

    await expect(
      runPackageJob(
        job(),
        run,
        (current) => seen.push(current),
        () => false,
      ),
    ).resolves.toMatchObject({ state: 'done' })
    expect(seen).toHaveLength(2)

    const paused = vi.fn<(id: string) => Promise<PackageJob>>()
    await runPackageJob(
      job(),
      paused,
      () => {},
      () => true,
    )
    expect(paused).not.toHaveBeenCalled()
  })
})
