import { afterEach, describe, expect, it } from 'vitest'
import { createApp, h, type App } from 'vue'
import { i18n } from '../../shared/i18n'
import type { SchemaChange } from '../schema/schemaChanges'
import type { PackagePreview } from './packages'
import PackageStructure from './PackageStructure.vue'

type Project = NonNullable<PackagePreview['project']>

let app: App | undefined

afterEach(() => {
  app?.unmount()
  app = undefined
})

const REMOVED: SchemaChange = {
  kind: 'model.removed',
  touchesData: true,
  needsMigration: false,
  covered: false,
  migration: null,
  model: { id: 'm', apiKey: 'clients', label: 'Clients', kind: 'collection' },
  field: null,
  locale: null,
  details: [],
}

function text(overrides: Partial<Project>): string {
  const root = document.createElement('div')
  const project: Project = {
    files: { added: [], changed: [], removed: [] },
    valid: true,
    changes: [],
    settings: [],
    settingsUnavailable: null,
    pending: false,
    ...overrides,
  }
  app?.unmount()
  app = createApp({ render: () => h(PackageStructure, { project }) })
  app.use(i18n).mount(root)

  return (root.textContent ?? '').replace(/\s+/g, ' ')
}

describe("what a package's structure changes", () => {
  it('warns of the models it deletes, with their records when they are counted', () => {
    const counted = text({ changes: [REMOVED], removedRecords: { m: 8 } })

    expect(counted).toContain('1 model it does not have will be deleted')
    expect(counted).toContain('Clients 8 records')
    expect(counted).toContain('Importing does not change the structure yet')
    // An inspection made before the records were counted.
    expect(text({ changes: [REMOVED] })).not.toContain('records Importing')
  })

  it("counts a form's submissions, which go with it", () => {
    const form = { id: 'm', apiKey: 'contact', label: 'Contact', kind: 'form' as const }

    expect(text({ changes: [{ ...REMOVED, model: form }], removedRecords: { m: 3 } })).toContain(
      'Contact 3 submissions',
    )
  })

  it('says that it cannot be applied here, instead of announcing a deletion', () => {
    const blocked = text({
      blocked: true,
      changes: [{ ...REMOVED, needsMigration: true }],
      removedRecords: { m: 8 },
    })

    expect(blocked).toContain('This structure cannot be applied here')
    expect(blocked).toContain('Clients 8 records · Needs a migration')
    expect(blocked).toContain('delete here first the models marked')
    expect(blocked).not.toContain('will be deleted')
    expect(blocked).not.toContain('you review and apply')
  })

  it('offers no deletion as the way out when a conversion is what keeps it', () => {
    const converted: SchemaChange = { ...REMOVED, kind: 'field.changed', needsMigration: true }
    const blocked = text({ blocked: true, changes: [converted] })

    expect(blocked).toContain('This structure cannot be applied here')
    expect(blocked).not.toContain('delete here first')
  })

  it('names the settings that change, and when', () => {
    const settings = text({ settings: ['name', 'dashboardNote'] })

    expect(settings).toContain('Project name')
    expect(settings).toContain('Dashboard note')
    expect(settings).toContain('The models, languages, and menu are the same as here.')
    expect(settings).toContain('The settings change as soon as you import.')
    expect(text({ settings: ['name'], changes: [REMOVED] })).toContain('The structure does not')
  })

  it('leaves out the settings of someone who may not import them', () => {
    const developer = text({ settings: ['name'], settingsUnavailable: 'admins_only' })

    expect(developer).not.toContain('Project name')
    expect(developer).toContain('The models, languages, and menu are the same as here.')
  })

  it('says everything is the same only when no file differs either', () => {
    const same = 'The schema and settings are the same as here.'

    expect(text({})).toContain(same)
    expect(
      text({ files: { added: ['seeders/one.json'], changed: [], removed: [] } }),
    ).not.toContain(same)
    expect(text({ valid: false })).not.toContain('the same as here')
  })
})
