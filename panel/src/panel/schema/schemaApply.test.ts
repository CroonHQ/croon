import { describe, expect, it } from 'vitest'
import {
  applyBlock,
  applyStages,
  waitsToVerify,
  changeCounts,
  confirmation,
  historyMigrations,
  historySeeders,
  invalidFields,
  migrationConflicts,
  historyKind,
  historyPlan,
  describeHistoryPlan,
  historyTellsBackup,
  migrationReports,
  namedRecords,
  rowLinks,
  exampleText,
  type ApplyReport,
  type SchemaApplication,
} from './schemaApply'
import type { PendingMigration, SchemaChange, SchemaChanges } from './schemaChanges'

function change(overrides: Partial<SchemaChange> = {}): SchemaChange {
  return {
    kind: 'model.changed',
    touchesData: false,
    needsMigration: false,
    covered: false,
    migration: null,
    model: null,
    field: null,
    locale: null,
    details: [],
    ...overrides,
  }
}

function result(overrides: Partial<SchemaChanges> = {}): SchemaChanges {
  return {
    valid: true,
    errors: {},
    errorLines: {},
    hash: 'b'.repeat(64),
    appliedHash: 'a'.repeat(64),
    inSync: false,
    baseline: 'known',
    changes: [change()],
    migrations: [],
    seeders: [],
    ...overrides,
  }
}

describe('changeCounts', () => {
  const field = (id: string) => ({ id, apiKey: id, label: id, type: 'text' })

  it('counts every change, the safe ones, and those that touch data', () => {
    expect(
      changeCounts([
        change({ kind: 'field.added', field: field('a') }),
        change({ kind: 'field.removed', field: field('b'), touchesData: true }),
        change({ kind: 'field.added', field: field('c') }),
      ]),
    ).toEqual([
      { key: 'total', count: 3, label: 'summaryTotal' },
      { key: 'safe', count: 2, label: 'summarySafe' },
      { key: 'data', count: 1, label: 'summaryData' },
    ])
  })

  it('counts a type change and the settings that follow it as one change', () => {
    const subtitle = field('subtitle')

    expect(
      changeCounts([
        change({
          kind: 'field.changed',
          field: subtitle,
          touchesData: true,
          needsMigration: true,
          details: [{ property: 'type', from: 'text', to: 'longText' }],
        }),
        change({ kind: 'field.changed', field: subtitle, details: [{ property: 'settings' }] }),
        change({ kind: 'field.changed', field: subtitle, details: [{ property: 'presentation' }] }),
      ]),
    ).toEqual([
      { key: 'total', count: 1, label: 'summaryTotal' },
      { key: 'safe', count: 0, label: 'summarySafe' },
      { key: 'data', count: 1, label: 'summaryData' },
    ])
  })
})

describe('applyBlock', () => {
  it('lets valid pending changes be applied', () => {
    expect(applyBlock(result())).toBeNull()
  })

  it('applies files that differ only in how they are written, or whose baseline is unknown', () => {
    expect(applyBlock(result({ changes: [], baseline: 'unknown' }))).toBeNull()
  })

  it('says why the changes cannot be applied', () => {
    expect(applyBlock(result({ valid: false }))).toBe('invalid')
    expect(applyBlock(result({ inSync: true, changes: [] }))).toBe('inSync')
    expect(
      applyBlock(
        result({ changes: [change(), change({ needsMigration: true, touchesData: true })] }),
      ),
    ).toBe('needsMigration')
  })

  it('applies pending seeders alone, unless one cannot run here', () => {
    const seeder = {
      id: 's1',
      file: 'seeders/news/s1.json',
      model: { id: 'm_news', apiKey: 'news', label: 'News' },
      title: 'Hola',
      status: 'published' as const,
      problems: [],
      notes: [],
    }

    expect(applyBlock(result({ inSync: true, changes: [], seeders: [seeder] }))).toBeNull()
    expect(
      applyBlock(
        result({
          inSync: true,
          changes: [],
          seeders: [{ ...seeder, model: null, problems: [{ code: 'model_missing' }] }],
        }),
      ),
    ).toBe('seederInvalid')
  })

  it('applies changes a migration covers, unless a migration cannot run here', () => {
    const covered = change({
      needsMigration: true,
      touchesData: true,
      covered: true,
      migration: 'm',
    })

    expect(applyBlock(result({ changes: [covered], migrations: [migration()] }))).toBeNull()
    expect(
      applyBlock(
        result({
          changes: [covered],
          migrations: [migration({ problems: [{ step: 0, code: 'field_differs' }] })],
        }),
      ),
    ).toBe('migrationMismatch')
    expect(applyBlock(result({ inSync: true, changes: [], migrations: [migration()] }))).toBeNull()
  })
})

function migration(overrides: Partial<PendingMigration> = {}): PendingMigration {
  return {
    id: '20261121T214500Z-1a2b3c4d',
    file: 'migrations/20261121T214500Z-1a2b3c4d-convert.json',
    description: 'Convert News › Body from longText to text',
    createdAt: '2026-11-21T21:45:00Z',
    fromHash: null,
    toHash: null,
    state: 'pending',
    steps: [
      {
        kind: 'convertField',
        model: { id: 'm_news00000000', apiKey: 'news', label: 'News' },
        field: { id: 'f_body00000000', apiKey: 'body', label: 'Body' },
        from: { type: 'longText', localized: false },
        to: { type: 'text', localized: false },
        options: { type: 'text', settings: {} },
      },
    ],
    problems: [],
    ...overrides,
  }
}

describe('confirmation', () => {
  it('asks to type the project name in production only', () => {
    expect(confirmation('production')).toBe('typeName')
    expect(confirmation('staging')).toBe('button')
    expect(confirmation('development')).toBe('button')
  })
})

describe('invalidFields', () => {
  it('lists the fields failed most first, then by name', () => {
    expect(
      invalidFields({
        id: 'm_news00000000',
        apiKey: 'news',
        label: 'News',
        count: 3,
        fields: { title: 1, price: 3, body: 1 },
      }),
    ).toEqual(['price', 'body', 'title'])
  })
})

describe('history entries', () => {
  const entry = (summary: Partial<SchemaApplication['summary']>, backup: string | null = null) =>
    ({
      id: '019a8b7c-0000-7000-8000-000000000001',
      jobId: '019a8b7c-0000-7000-8000-000000000002',
      environment: 'production',
      actor: { type: 'token', id: 't', name: 'Deploy' },
      fromHash: null,
      toHash: 'b'.repeat(64),
      summary: { baseline: 'known', counts: {}, changes: [], ...summary },
      backup,
      invalidRecords: 0,
      createdAt: '2026-11-21T10:00:00Z',
    }) satisfies SchemaApplication
  const subtitle = { id: 'f1', apiKey: 'subtitle', label: 'Subtitle', type: 'text' }

  it('says what an apply did, counting a field once however many of its parts changed', () => {
    const applied = entry({
      changes: [
        change({ kind: 'field.changed', field: subtitle, details: [{ property: 'type' }] }),
        change({ kind: 'field.changed', field: subtitle, details: [{ property: 'settings' }] }),
      ],
      migrations: [{ id: 'a', file: 'a.json', description: 'Convert', skipped: false }],
    })

    expect(historyKind(applied)).toBe('plan')
    expect(historyPlan(applied)).toEqual([
      { key: 'fieldsChanged', count: 1 },
      { key: 'migrations', count: 1 },
    ])
  })

  it('says what an apply did in one sentence', () => {
    const t = (key: string, params?: Record<string, unknown>) =>
      key.endsWith('.sentence') ? String(params?.plan) : (key.split('.').pop() ?? '')
    const join = (items: string[]) => items.join(' and ')

    expect(
      describeHistoryPlan(
        [
          { key: 'modelsAdded', count: 1 },
          { key: 'migrations', count: 2 },
        ],
        t,
        join,
      ),
    ).toBe('ModelsAdded and migrations')
    expect(describeHistoryPlan([], t, join)).toBe('')
  })

  it('counts the records of initial data it created, even when nothing else changed', () => {
    const seeded = entry({
      seeders: [
        { id: 's1', file: 's1.json', model: 'author', title: 'Marc', outcome: 'created' },
        { id: 's2', file: 's2.json', model: 'author', title: 'Ada', outcome: 'skipped' },
      ],
    })

    expect(historyKind(seeded)).toBe('plan')
    expect(historyPlan(seeded)).toEqual([{ key: 'seeders', count: 1 }])
  })

  it('labels an installation made from a package or the example, which has nothing to back up', () => {
    expect(historyKind(entry({ origin: 'package' }))).toBe('package')
    expect(historyKind(entry({ origin: 'example' }))).toBe('example')
    expect(historyKind(entry({ baseline: 'unknown' }))).toBe('files')
    expect(historyKind(entry({}))).toBe('rewritten')
    expect(historyTellsBackup(entry({ origin: 'package' }))).toBe(false)
    expect(historyTellsBackup(entry({}))).toBe(true)
    expect(historyTellsBackup(entry({ origin: 'apply' }, 'backup.zip'))).toBe(true)
  })

  it('adds up what each migration did to the records, when it was kept', () => {
    const applied = entry({
      migrations: [
        {
          id: 'a',
          file: 'a.json',
          description: 'Convert',
          outcomes: [
            { kept: 3, changed: 1, cleared: 0 },
            { kept: 2, changed: 0, cleared: 1 },
          ],
          skipped: false,
        },
        { id: 'b', file: 'b.json', description: 'Old', skipped: false },
      ],
    })

    expect(historyMigrations(applied, (key) => key).run).toEqual([
      { id: 'a', name: 'Convert', outcome: { kept: 5, changed: 1, cleared: 1, deleted: 0 } },
      { id: 'b', name: 'Old', outcome: null },
    ])
  })
})

describe('applyStages', () => {
  const report: ApplyReport = {
    hash: 'b'.repeat(64),
    appliedHash: 'a'.repeat(64),
    environment: 'production',
    backupRequired: true,
    baseline: 'known',
    changes: [],
    invalid: { count: 0, samples: [], models: [] },
    duplicates: [],
    backup: null,
  }

  it('makes the backup first, verifies it, then applies', () => {
    expect(
      applyStages({ ...report, stage: 'backup', backupProgress: { processed: 1, total: 4 } }),
    ).toEqual([
      { key: 'backup', state: 'active', percent: 25 },
      { key: 'verify', state: 'waiting', percent: 0 },
      { key: 'apply', state: 'waiting', percent: null },
    ])
    expect(
      applyStages({
        ...report,
        stage: 'verify',
        backupProgress: { processed: 4, total: 4 },
        verifyProgress: { processed: 0, total: 0 },
      }),
    ).toEqual([
      { key: 'backup', state: 'done', percent: 100 },
      { key: 'verify', state: 'active', percent: null },
      { key: 'apply', state: 'waiting', percent: null },
    ])
    expect(
      applyStages({
        ...report,
        stage: 'verify',
        backupProgress: { processed: 4, total: 4 },
        verifyProgress: { processed: 3, total: 4 },
      })[1],
    ).toEqual({ key: 'verify', state: 'active', percent: 75 })
    expect(
      applyStages({
        ...report,
        stage: 'apply',
        backupProgress: { processed: 4, total: 4 },
        verifyProgress: { processed: 4, total: 4 },
      }),
    ).toEqual([
      { key: 'backup', state: 'done', percent: 100 },
      { key: 'verify', state: 'done', percent: 100 },
      { key: 'apply', state: 'active', percent: null },
    ])
  })

  it('leaves the verification out of an apply whose backup was made before it was verified', () => {
    expect(
      applyStages({ ...report, stage: 'apply', backupProgress: { processed: 4, total: 4 } }),
    ).toEqual([
      { key: 'backup', state: 'done', percent: 100 },
      { key: 'apply', state: 'active', percent: null },
    ])
  })

  it('runs the migrations between the backup and applying', () => {
    const progress = { processed: 1, total: 4, migration: 'm' }

    expect(
      applyStages({
        ...report,
        stage: 'migrate',
        backupProgress: { processed: 4, total: 4 },
        migrateProgress: progress,
      }),
    ).toEqual([
      { key: 'backup', state: 'done', percent: 100 },
      { key: 'migrate', state: 'active', percent: 25 },
      { key: 'apply', state: 'waiting', percent: null },
    ])
    expect(applyStages({ ...report, stage: 'backup', migrateProgress: progress })[0]).toEqual({
      key: 'migrate',
      state: 'waiting',
      percent: 0,
    })
    expect(applyStages({ ...report, stage: 'done', migrateProgress: progress })).toEqual([
      { key: 'migrate', state: 'done', percent: 100 },
      { key: 'apply', state: 'done', percent: 100 },
    ])
  })

  it('runs the seeders after applying', () => {
    const progress = { processed: 1, total: 4, created: 1, skipped: 0 }

    expect(applyStages({ ...report, stage: 'apply', seedProgress: progress })).toEqual([
      { key: 'apply', state: 'active', percent: null },
      { key: 'seed', state: 'waiting', percent: 0 },
    ])
    expect(applyStages({ ...report, stage: 'seed', seedProgress: progress })).toEqual([
      { key: 'apply', state: 'done', percent: 100 },
      { key: 'seed', state: 'active', percent: 25 },
    ])
    expect(applyStages({ ...report, stage: 'done', seedProgress: progress })[1]).toEqual({
      key: 'seed',
      state: 'done',
      percent: 100,
    })
  })

  it('has no backup stage without a backup made for it, and no total before it is known', () => {
    expect(applyStages({ ...report, stage: 'apply', backupProgress: null })).toEqual([
      { key: 'apply', state: 'active', percent: null },
    ])
    expect(
      applyStages({ ...report, stage: 'backup', backupProgress: { processed: 0, total: 0 } })[0],
    ).toEqual({ key: 'backup', state: 'active', percent: null })
  })
})

describe('migrationReports', () => {
  const base: ApplyReport = {
    hash: 'b'.repeat(64),
    appliedHash: 'a'.repeat(64),
    environment: 'production',
    backupRequired: true,
    baseline: 'known',
    changes: [],
    invalid: { count: 0, samples: [], models: [] },
    duplicates: [],
    backup: null,
  }
  const tally = (count: number) => ({ count, samples: count > 0 ? ['r1'] : [] })

  it('lists what the check found for each step of the pending migrations, without empty counts', () => {
    const report: ApplyReport = {
      ...base,
      migrations: [migration(), migration({ id: 'old', state: 'waiting' })],
      migrationChecks: {
        '20261121T214500Z-1a2b3c4d:0': {
          records: { kept: tally(0), changed: tally(2), cleared: tally(1) },
          uniqueConflicts: tally(0),
          invalid: tally(0),
        },
      },
    }
    const [first] = migrationReports(report)

    expect(migrationReports(report)).toHaveLength(1)
    expect(first?.steps[0]?.rows).toEqual([
      { key: 'changed', count: 2, samples: ['r1'] },
      { key: 'cleared', count: 1, samples: ['r1'] },
    ])
    expect(migrationConflicts(report)).toBe(false)
  })

  it('counts deleted records and unique clashes, which keep it from being confirmed', () => {
    const report: ApplyReport = {
      ...base,
      migrations: [migration()],
      migrationChecks: {
        '20261121T214500Z-1a2b3c4d:0': { deleted: tally(3), uniqueConflicts: tally(2) },
      },
    }

    expect(migrationReports(report)[0]?.steps[0]?.rows.map((row) => row.key)).toEqual([
      'deleted',
      'conflicts',
    ])
    expect(migrationConflicts(report)).toBe(true)
    expect(
      migrationReports({ ...base, migrations: [migration()], migrationChecks: [] })[0]?.steps[0]
        ?.rows,
    ).toEqual([])
  })
  it('keeps the examples of each step, and names the records the report shows by model', () => {
    const report: ApplyReport = {
      ...base,
      migrations: [migration()],
      migrationChecks: {
        '20261121T214500Z-1a2b3c4d:0': {
          records: { kept: { count: 4, samples: ['k1'] }, changed: tally(2), cleared: tally(0) },
          examples: [{ id: 'r2', from: 'a\nb', to: 'a b' }],
        },
      },
    }
    const [first] = migrationReports(report)
    const model = first?.steps[0]?.step.model.id ?? ''

    expect(first?.steps[0]?.examples).toEqual([{ id: 'r2', from: 'a\nb', to: 'a b' }])
    expect(namedRecords(report)).toEqual(new Map([[model, ['r1', 'r2']]]))
  })
})

describe('rowLinks', () => {
  const examples = [
    { id: 'r1', from: 'a', to: 'b' },
    { id: 'r2', from: 'c', to: 'd' },
  ]

  it('links no record the examples already link', () => {
    expect(rowLinks({ key: 'changed', count: 2, samples: ['r1', 'r2'] }, examples)).toEqual([])
  })

  it('keeps every sample when the count has records the examples leave out', () => {
    expect(rowLinks({ key: 'changed', count: 5, samples: ['r1', 'r2'] }, examples)).toEqual([
      'r1',
      'r2',
    ])
    expect(rowLinks({ key: 'invalid', count: 1, samples: ['r9'] }, examples)).toEqual(['r9'])
  })
})

describe('exampleText', () => {
  it('shows a value on one short line', () => {
    expect(exampleText('Hello', '(empty)')).toBe('Hello')
    expect(exampleText(null, '(empty)')).toBe('(empty)')
    expect(exampleText('', '(empty)')).toBe('(empty)')
    expect(exampleText([], '(empty)')).toBe('(empty)')
    expect(exampleText(3, '(empty)')).toBe('3')
    expect(exampleText(['a', 'b'], '(empty)')).toBe('a, b')
    expect(exampleText({ en: 'Hello', ca: null }, '(empty)')).toBe('en: Hello · ca: (empty)')
    expect(exampleText({ en: { a: 1 } }, '(empty)')).toBe('{"en":{"a":1}}')
  })
})

describe('historyMigrations', () => {
  it('counts the migrations recorded without running apart from those run', () => {
    const entry: SchemaApplication = {
      id: '019a8b7c-0000-7000-8000-000000000001',
      jobId: '019a8b7c-0000-7000-8000-000000000002',
      environment: 'production',
      actor: { type: 'user', id: '019a8b7c-0000-7000-8000-000000000003', name: 'Ada' },
      fromHash: null,
      toHash: 'b'.repeat(64),
      summary: {
        baseline: 'known',
        counts: {},
        changes: [],
        migrations: [
          { id: 'a', file: 'migrations/a.json', description: 'Convert', skipped: false },
          { id: 'b', file: 'migrations/b.json', description: 'Delete', skipped: true },
        ],
      },
      backup: null,
      invalidRecords: 0,
      createdAt: '2026-11-21T10:00:00Z',
    }

    const names = (t: (key: string, params?: Record<string, unknown>) => string) =>
      historyMigrations(entry, t).run.map((migration) => migration.name)

    expect(names((key) => key)).toEqual(['Convert'])
    expect(historyMigrations(entry, (key) => key).skipped).toBe(1)

    // Once its steps are kept, the panel names it in its own language.
    entry.summary.migrations?.push({
      id: 'c',
      file: 'migrations/c.json',
      description: 'Delete the model News (news) and its records',
      steps: [
        {
          kind: 'deleteModel',
          model: { id: 'm_news', apiKey: 'news', label: 'News' },
          field: null,
          from: null,
          to: null,
          options: {},
        },
      ],
      skipped: false,
    })
    const translate = (key: string, params?: Record<string, unknown>) =>
      key === 'panel.schemaChanges.migrationSteps.deleteModel'
        ? `Elimina ${String(params?.model)}.`
        : key
    expect(names(translate)).toEqual(['Convert', 'Elimina News'])

    // A model this installation never had leaves a step without a name for it.
    const [unnamed] = entry.summary.migrations?.splice(2) ?? []
    unnamed?.steps?.forEach((step) => (step.model = { id: 'm_news', apiKey: '', label: '' }))
    if (unnamed) entry.summary.migrations?.push(unnamed)
    expect(names(translate)).toEqual(['Convert', 'Delete the model News (news) and its records'])
  })
})

describe('historySeeders', () => {
  it('counts the seeders that created their record and those skipped', () => {
    const entry: SchemaApplication = {
      id: '019a8b7c-0000-7000-8000-000000000001',
      jobId: '019a8b7c-0000-7000-8000-000000000002',
      environment: 'production',
      actor: { type: 'user', id: '019a8b7c-0000-7000-8000-000000000003', name: 'Ada' },
      fromHash: 'b'.repeat(64),
      toHash: 'b'.repeat(64),
      summary: {
        baseline: 'known',
        counts: {},
        changes: [],
        seeders: [
          { id: 'a', file: 'seeders/news/a.json', model: 'news', title: 'A', outcome: 'created' },
          { id: 'b', file: 'seeders/news/b.json', model: 'news', title: 'B', outcome: 'created' },
          { id: 'c', file: 'seeders/home/c.json', model: 'home', title: 'C', outcome: 'skipped' },
        ],
      },
      backup: null,
      invalidRecords: 0,
      createdAt: '2026-11-22T10:00:00Z',
    }

    expect(historySeeders(entry)).toEqual({ created: 2, skipped: 1 })
    expect(historySeeders({ ...entry, summary: { ...entry.summary, seeders: undefined } })).toEqual(
      {
        created: 0,
        skipped: 0,
      },
    )
  })
})

describe('waitsToVerify', () => {
  const base: ApplyReport = {
    hash: 'b'.repeat(64),
    appliedHash: 'a'.repeat(64),
    environment: 'production',
    backupRequired: true,
    baseline: 'known',
    changes: [],
    invalid: { count: 0, samples: [], models: [] },
    duplicates: [],
    backup: null,
  }

  it('waits only at the verify stage while no verification is under way', () => {
    expect(waitsToVerify({ ...base, stage: 'verify', verifyProgress: null })).toBe(true)
    expect(
      waitsToVerify({ ...base, stage: 'verify', verifyProgress: { processed: 1, total: 4 } }),
    ).toBe(false)
    expect(waitsToVerify({ ...base, stage: 'backup' })).toBe(false)
    expect(waitsToVerify(null)).toBe(false)
  })
})
