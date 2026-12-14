import { describe, expect, it } from 'vitest'
import {
  applyPlan,
  changeRows,
  changesState,
  changeTag,
  describeApplyPlan,
  describeChange,
  describeRow,
  describeStepRecords,
  fieldTypeLabel,
  migrationRecords,
  migrationTitle,
  rowTag,
  describeMigrationProblem,
  describeSeederIssue,
  describeMigrationStep,
  groupChanges,
  schemaFileErrors,
  type MigrationStepSummary,
  type PendingMigration,
  type SchemaChange,
  type SchemaChanges,
} from './schemaChanges'

const news = { id: 'm_news00000000', apiKey: 'news', label: 'News', kind: 'collection' as const }
const hero = { id: 'm_hero00000000', apiKey: 'hero', label: 'Hero', kind: 'block' as const }
const title = { id: 'f_title0000000', apiKey: 'title', label: 'Title', type: 'text' }

function change(overrides: Partial<SchemaChange>): SchemaChange {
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

/** Echoes the key and its parameters, so tests read what the screen would translate. */
const t = (key: string, params?: Record<string, unknown>) =>
  params && Object.keys(params).length > 0 ? `${key} ${JSON.stringify(params)}` : key

describe('groupChanges', () => {
  it('puts the languages first, each model with its fields, and the menu last', () => {
    const changes = [
      change({ kind: 'locale.added', locale: { code: 'ca', name: 'Català' } }),
      change({ kind: 'model.changed', model: news }),
      change({ kind: 'field.added', model: hero, field: title }),
      change({ kind: 'field.removed', model: news, field: title }),
      change({ kind: 'navigation.changed' }),
      change({ kind: 'locales.reordered' }),
    ]

    expect(
      groupChanges(changes).map((group) => [group.key, group.changes.map((item) => item.kind)]),
    ).toEqual([
      ['languages', ['locale.added', 'locales.reordered']],
      ['model-m_news00000000', ['model.changed', 'field.removed']],
      ['model-m_hero00000000', ['field.added']],
      ['arrangement', ['navigation.changed']],
    ])
  })

  it('leaves out sections without changes', () => {
    expect(groupChanges([])).toEqual([])
  })
})

describe('describeChange', () => {
  it('shows renames as the old and new API names', () => {
    const lines = describeChange(
      change({
        kind: 'field.changed',
        model: news,
        field: { ...title, apiKey: 'headline', label: 'Headline' },
        details: [
          { property: 'apiKey', from: 'title', to: 'headline' },
          { property: 'label', from: 'Title', to: 'Headline' },
        ],
      }),
      t,
    )

    expect(lines).toEqual([
      {
        text: 'panel.schemaChanges.fieldRenamed {"label":"Headline","apiKey":"headline"}',
        rename: { from: 'title', to: 'headline' },
      },
      {
        text: 'panel.schemaChanges.fieldRelabelled {"label":"Headline","apiKey":"headline","from":"Title","to":"Headline"}',
      },
    ])
  })

  it('gives the changes that touch data a sentence of their own', () => {
    const lines = describeChange(
      change({
        kind: 'field.changed',
        model: news,
        field: title,
        touchesData: true,
        details: [
          { property: 'type', from: 'text', to: 'longText' },
          { property: 'localized', from: false, to: true },
          { property: 'required', from: false, to: true },
        ],
      }),
      (key) => key,
    )

    expect(lines.map((line) => line.text)).toEqual([
      'panel.schemaChanges.typeChanged',
      'panel.schemaChanges.translationOn',
      'panel.schemaChanges.requiredOn',
    ])
  })

  it('names a model’s kinds and access, and lists its other properties together in words', () => {
    const words = (key: string, params?: Record<string, unknown>) =>
      key.startsWith('panel.schemaChanges.properties.model.')
        ? `the ${key.split('.').pop()}`
        : t(key, params)
    const lines = describeChange(
      change({
        model: news,
        details: [
          { property: 'kind', from: 'collection', to: 'singleton' },
          { property: 'publicRead', from: false, to: true },
          { property: 'description' },
          { property: 'titleField' },
          { property: 'fieldOrder' },
          { property: 'somethingNew' },
        ],
      }),
      words,
      (items) => items.join(' + '),
    )

    expect(lines.map((line) => line.text)).toEqual([
      'panel.schemaChanges.kindChanged {"from":"panel.kinds.collection","to":"panel.kinds.singleton"}',
      'panel.schemaChanges.publicReadOn',
      'panel.schemaChanges.fieldOrder',
      'panel.schemaChanges.modelProperties {"names":"the description + the titleField + the somethingNew"}',
    ])
  })

  it('names types as the type picker does, and a model added with its fields and access', () => {
    const added = describeChange(
      change({
        kind: 'model.added',
        model: {
          ...news,
          publicRead: false,
          fields: [
            { ...title, settings: {} },
            {
              id: 'f_body',
              apiKey: 'body',
              label: 'Body',
              type: 'longText',
              settings: { format: 'markdown' },
            },
          ],
        },
      }),
      t,
    )
    const field = describeChange(
      change({ kind: 'field.added', model: news, field: { ...title, settings: {} } }),
      t,
    )

    expect(added.map((line) => line.text)).toEqual([
      'panel.schemaChanges.modelAdded',
      'panel.schemaChanges.modelPrivateRead',
      'panel.schemaChanges.modelFields {"fields":"Title (panel.fieldVariants.singleLine.label), Body (panel.fieldVariants.markdown.label)"}',
    ])
    expect(field[0]?.text).toBe(
      'panel.schemaChanges.fieldAdded {"id":"f_title0000000","apiKey":"title","label":"Title","type":"panel.fieldVariants.singleLine.label","settings":{}}',
    )
    expect(
      describeChange(change({ kind: 'model.added', model: { ...hero, fields: [] } }), t).map(
        (line) => line.text,
      ),
    ).toEqual(['panel.schemaChanges.blockAdded', 'panel.schemaChanges.modelNoFields'])
  })

  it('describes languages by name and code', () => {
    const catalan = { code: 'ca', name: 'Català' }

    expect(
      describeChange(
        change({
          kind: 'locale.changed',
          locale: catalan,
          details: [
            { property: 'name', from: 'Catalan', to: 'Català' },
            { property: 'status', from: 'public', to: 'hidden' },
          ],
        }),
        t,
      ).map((line) => line.text),
    ).toEqual([
      'panel.schemaChanges.localeRenamed {"code":"ca","from":"Catalan","to":"Català"}',
      'panel.schemaChanges.localeHidden {"code":"ca","name":"Català"}',
    ])
    expect(
      describeChange(
        change({
          kind: 'locale.primaryChanged',
          locale: catalan,
          details: [{ property: 'primary', from: 'en', to: 'ca' }],
        }),
        t,
      ),
    ).toEqual([
      { text: 'panel.schemaChanges.primaryChanged {"code":"ca","name":"Català","from":"en"}' },
    ])
  })

  it('says a new required field needs values', () => {
    expect(
      describeChange(
        change({ kind: 'field.added', model: news, field: title, touchesData: true }),
        (key) => key,
      ),
    ).toEqual([{ text: 'panel.schemaChanges.fieldAddedRequired' }])
  })
})

describe('changesState', () => {
  const result = (overrides: Partial<SchemaChanges>): SchemaChanges => ({
    valid: true,
    errors: {},
    errorLines: {},
    hash: 'a',
    appliedHash: 'a',
    inSync: true,
    baseline: 'known',
    changes: [],
    migrations: [],
    seeders: [],
    ...overrides,
  })

  it('says the files match only when the database is in sync', () => {
    expect(changesState(result({}))).toBe('inSync')
    expect(changesState(result({ inSync: false }))).toBe('rewritten')
    expect(changesState(result({ inSync: false, changes: [change({ model: news })] }))).toBe(
      'changes',
    )
  })

  it('lists pending seeders even when the files are in sync', () => {
    const seeder = {
      id: 's1',
      file: 'seeders/news/s1.json',
      model: null,
      title: '',
      status: 'draft' as const,
      problems: [],
      notes: [],
    }

    expect(changesState(result({ seeders: [seeder] }))).toBe('changes')
  })

  it('puts invalid files and an unknown baseline before any change', () => {
    expect(changesState(result({ valid: false, inSync: false }))).toBe('invalid')
    expect(changesState(result({ baseline: 'unknown', inSync: false }))).toBe('unknownBaseline')
  })
})

describe('describeChange of a block model', () => {
  it('says its blocks go with it', () => {
    expect(describeChange(change({ kind: 'model.removed', model: hero }), (key) => key)).toEqual([
      { text: 'panel.schemaChanges.blockRemoved' },
    ])
  })
})

describe('schemaFileErrors', () => {
  it('splits each error into its file, path, and line', () => {
    expect(
      schemaFileErrors({
        errors: {
          'models/broken.json': 'invalid_json',
          'models/news.json: layout.0': 'unknown_field',
        },
        errorLines: { 'models/news.json: layout.0': 214 },
      }),
    ).toEqual([
      {
        key: 'models/broken.json',
        file: 'models/broken.json',
        path: null,
        line: null,
        code: 'invalid_json',
      },
      {
        key: 'models/news.json: layout.0',
        file: 'models/news.json',
        path: 'layout.0',
        line: 214,
        code: 'unknown_field',
      },
    ])
  })
})

describe('changeTag', () => {
  it('tells a change no migration covers from a covered one', () => {
    expect(changeTag(change({ needsMigration: true, touchesData: true }))).toBe('migration')
    expect(
      changeTag(change({ needsMigration: true, touchesData: true, covered: true, migration: 'x' })),
    ).toBe('covered')
    expect(changeTag(change({ touchesData: true }))).toBe('data')
    expect(changeTag(change({}))).toBe('safe')
  })
})

describe('describeMigrationStep', () => {
  const step = (overrides: Partial<MigrationStepSummary>): MigrationStepSummary => ({
    kind: 'convertField',
    model: { id: news.id, apiKey: 'news', label: 'News' },
    field: { id: title.id, apiKey: 'title', label: 'Title' },
    from: { type: 'longText', localized: false },
    to: { type: 'text', localized: false },
    options: { type: 'text', settings: {} },
    ...overrides,
  })

  it('says what each kind of step does', () => {
    expect(describeMigrationStep(step({}), t)).toBe(
      'panel.schemaChanges.migrationSteps.convertField {"model":"News","field":"Title","from":"panel.fieldVariants.longText.label","to":"panel.fieldVariants.singleLine.label"}',
    )
    expect(
      describeMigrationStep(step({ kind: 'translateField', options: { localized: true } }), t),
    ).toBe('panel.schemaChanges.migrationSteps.translationOn {"model":"News","field":"Title"}')
    expect(
      describeMigrationStep(step({ kind: 'translateField', options: { localized: false } }), t),
    ).toBe('panel.schemaChanges.migrationSteps.translationOff {"model":"News","field":"Title"}')
    expect(
      describeMigrationStep(step({ kind: 'deleteModel', field: null, from: null, to: null }), t),
    ).toBe('panel.schemaChanges.migrationSteps.deleteModel {"model":"News","field":""}')
  })
})

describe('describeMigrationProblem', () => {
  it('names the step and the shapes expected and found', () => {
    expect(
      describeMigrationProblem(
        {
          step: 0,
          code: 'field_differs',
          expected: { type: 'longText', localized: true },
          found: null,
        },
        t,
      ),
    ).toBe(
      'panel.schemaChanges.migrationProblems.field_differs {"step":1,"expected":"panel.fieldVariants.longText.label · panel.schemaChanges.translated","found":"—","errors":""}',
    )
  })
})

describe('describeMigrationProblem with errors', () => {
  it('lists the errors of a step that cannot be made', () => {
    expect(
      describeMigrationProblem(
        { step: 1, code: 'step_invalid', errors: { 'settings.models': 'invalid_reference' } },
        (key, params) => `${key} ${String(params?.errors)}`,
      ),
    ).toBe('panel.schemaChanges.migrationProblems.step_invalid settings.models: invalid_reference')
  })
})

describe('changesState with migrations', () => {
  it('lists pending migrations even without changes', () => {
    expect(
      changesState({
        valid: true,
        errors: {},
        errorLines: {},
        hash: 'a',
        appliedHash: 'a',
        inSync: true,
        baseline: 'known',
        changes: [],
        migrations: [
          {
            id: '20261121T214500Z-1a2b3c4d',
            file: 'migrations/20261121T214500Z-1a2b3c4d.json',
            description: 'Delete',
            createdAt: '2026-11-21T21:45:00Z',
            fromHash: null,
            toHash: null,
            state: 'pending',
            steps: [],
            problems: [],
          },
        ],
        seeders: [],
      }),
    ).toBe('changes')
  })
})

describe('describeSeederIssue', () => {
  const say = (key: string, params?: Record<string, unknown>) => `${key} ${JSON.stringify(params)}`

  it('lists the errors of values that cannot be created and the languages left out', () => {
    expect(describeSeederIssue({ code: 'not_unique', errors: { slug: 'not_unique' } }, say)).toBe(
      'panel.schemaChanges.seederIssues.not_unique {"errors":"slug: not_unique","locales":"","file":""}',
    )
    expect(describeSeederIssue({ code: 'locales_dropped', locales: ['fr', 'de'] }, say)).toBe(
      'panel.schemaChanges.seederIssues.locales_dropped {"errors":"","locales":"fr, de","file":""}',
    )
  })
})

describe('fieldTypeLabel', () => {
  it('tells variants of one type apart by their settings, and keeps an unknown type’s name', () => {
    expect(fieldTypeLabel('longText', { format: 'markdown' }, t)).toBe(
      'panel.fieldVariants.markdown.label',
    )
    expect(fieldTypeLabel('longText', undefined, t)).toBe('panel.fieldVariants.longText.label')
    expect(fieldTypeLabel('signature', {}, t)).toBe('signature')
  })
})

describe('changeRows', () => {
  const body = { id: 'f_body00000000', apiKey: 'body', label: 'Body', type: 'longText' }
  const typeChange = change({
    kind: 'field.changed',
    model: news,
    field: body,
    touchesData: true,
    needsMigration: true,
    covered: true,
    migration: 'm1',
    details: [
      { property: 'type', from: 'text', to: 'longText', toSettings: { format: 'markdown' } },
    ],
  })
  const settings = change({
    kind: 'field.changed',
    model: news,
    field: body,
    details: [{ property: 'settings' }],
  })
  const presentation = change({
    kind: 'field.changed',
    model: news,
    field: body,
    details: [{ property: 'presentation' }],
  })
  const titleSettings = change({
    kind: 'field.changed',
    model: news,
    field: title,
    details: [{ property: 'validations' }],
  })
  const titleEditor = change({
    kind: 'field.changed',
    model: news,
    field: title,
    details: [{ property: 'presentation' }],
  })
  const required = change({
    kind: 'field.changed',
    model: news,
    field: title,
    details: [{ property: 'required', from: false, to: true }],
  })

  it('folds a field’s settings into its type change, and its settings changes into one row', () => {
    const rows = changeRows([
      typeChange,
      settings,
      presentation,
      titleSettings,
      required,
      titleEditor,
    ])

    expect(rows.map((row) => [row.change, row.folded])).toEqual([
      [typeChange, [settings, presentation]],
      [titleSettings, [titleEditor]],
      [required, []],
    ])
    expect(rows.map(rowTag)).toEqual(['covered', 'safe', 'safe'])
  })

  it('says what came with a type change in one more line, and settings together', () => {
    const [withType, together] = changeRows([
      typeChange,
      settings,
      presentation,
      titleSettings,
      titleEditor,
    ])

    expect(withType && describeRow(withType, t).map((line) => line.text)).toEqual([
      'panel.schemaChanges.typeChanged {"label":"Body","apiKey":"body","from":"panel.fieldVariants.singleLine.label","to":"panel.fieldVariants.markdown.label"}',
      'panel.schemaChanges.settingsFollowType {"names":"settings, presentation"}',
    ])
    expect(together && describeRow(together, t).map((line) => line.text)).toEqual([
      'panel.schemaChanges.fieldProperties {"label":"Title","apiKey":"title","names":"validations, presentation"}',
    ])
  })
})

describe('migrations in words', () => {
  const convert: MigrationStepSummary = {
    kind: 'convertField',
    model: { id: news.id, apiKey: 'news', label: 'News' },
    field: { id: title.id, apiKey: 'title', label: 'Title' },
    from: { type: 'longText', localized: false, settings: { format: 'plain' } },
    to: { type: 'text', localized: false, settings: {} },
    options: { type: 'text', settings: {} },
    records: 12,
  }
  const migration = (steps: MigrationStepSummary[]): PendingMigration => ({
    id: 'm1',
    file: 'migrations/m1-convert.json',
    description: 'Convert News › Title from longText to text',
    createdAt: '2026-12-11T10:00:00Z',
    fromHash: null,
    toHash: null,
    state: 'pending',
    steps,
    problems: [],
  })
  const plural = (key: string, params?: Record<string, unknown>, count?: number) =>
    `${t(key, params)}${count === undefined ? '' : ` #${count}`}`

  it('names a migration by its one step, or by how many it has', () => {
    expect(migrationTitle(migration([convert]), t)).toBe(describeMigrationStep(convert, t))
    expect(migrationTitle(migration([convert, convert]), plural)).toBe(
      'panel.schemaChanges.migrationTitle {"n":2} #2',
    )
  })

  it('says under a one-step migration’s title the records it goes through, and nothing under more', () => {
    expect(migrationRecords(migration([convert]), plural)).toBe(
      describeStepRecords(convert, plural),
    )
    expect(migrationRecords(migration([convert, convert]), plural)).toBeNull()
  })

  it('counts the records a step goes through or deletes, when they were counted', () => {
    expect(describeStepRecords(convert, plural)).toBe(
      'panel.schemaChanges.migrationRecords.rewrites {"n":12,"model":"News"} #12',
    )
    expect(describeStepRecords({ ...convert, kind: 'deleteModel', records: 3 }, plural)).toBe(
      'panel.schemaChanges.migrationRecords.deletes {"n":3,"model":"News"} #3',
    )
    expect(describeStepRecords({ ...convert, records: 0 }, plural)).toBe(
      'panel.schemaChanges.migrationRecords.none {"n":0,"model":"News"} #0',
    )
    expect(describeStepRecords({ ...convert, records: null }, plural)).toBeNull()
  })

  it('says in one sentence what applying will do', () => {
    const result: SchemaChanges = {
      valid: true,
      errors: {},
      errorLines: {},
      hash: 'h',
      appliedHash: 'a',
      inSync: false,
      baseline: 'known',
      changes: [
        change({ kind: 'model.added', model: news }),
        change({ kind: 'field.added', model: news, field: title }),
        change({ kind: 'field.added', model: news, field: { ...title, id: 'f_other' } }),
        change({
          kind: 'field.changed',
          model: news,
          field: title,
          details: [{ property: 'label' }],
        }),
        change({
          kind: 'field.changed',
          model: news,
          field: title,
          details: [{ property: 'settings' }],
        }),
        change({ kind: 'navigation.changed' }),
      ],
      migrations: [migration([convert]), { ...migration([convert]), id: 'm2', state: 'skipped' }],
      seeders: [
        {
          id: 's1',
          file: 'seeders/s1.json',
          model: null,
          title: 'Home',
          status: 'published',
          problems: [],
          notes: [],
        },
      ],
    }
    const parts = applyPlan(result)

    expect(parts).toEqual([
      { key: 'modelsAdded', count: 1 },
      { key: 'fieldsAdded', count: 2 },
      { key: 'fieldsChanged', count: 1 },
      { key: 'othersChanged', count: 1 },
      { key: 'migrations', count: 1, records: 12 },
      { key: 'seeders', count: 1 },
    ])
    expect(
      describeApplyPlan(
        parts.filter((part) => ['modelsAdded', 'migrations'].includes(part.key)),
        (key, params) =>
          key.endsWith('.sentence') ? String(params?.plan) : (key.split('.').pop() ?? ''),
        (items) => items.join(' and '),
      ),
    ).toBe('ModelsAdded and migrationsOnRecords')
    expect(describeApplyPlan([], t)).toBe('')
  })
})
