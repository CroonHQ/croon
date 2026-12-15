import { afterEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '../../shared/api'
import { useSchema } from './useSchema'

const operation = vi.hoisted(() => vi.fn())

vi.mock('../../shared/api', async (original) => ({
  ...(await original<typeof import('../../shared/api')>()),
  operation,
}))

const schema = {
  hash: 'h',
  locales: [
    { code: 'ca', name: 'Català', status: 'public' },
    { code: 'en', name: 'English', status: 'public' },
  ],
  models: [
    {
      id: 'm_1',
      apiKey: 'news',
      kind: 'collection',
      label: 'News',
      description: '',
      publicRead: false,
      fields: [{ id: 'f_1', apiKey: 'title', type: 'text', label: 'Title' }],
    },
  ],
  converting: [{ modelId: 'm_1', fieldId: 'f_1' }],
  migrating: [],
  typeOrigins: {},
  navigation: { items: [] },
}

describe('useSchema', () => {
  afterEach(() => {
    operation.mockReset()
    useSchema().reset()
  })

  it('loads the schema and its status', async () => {
    operation.mockImplementation(async (name: string) =>
      name === 'schema.get'
        ? schema
        : {
            environment: 'development',
            schemaEditing: 'open',
            editable: true,
            valid: true,
            inSync: true,
            seeders: 2,
          },
    )
    const store = useSchema()

    await store.load()

    expect(store.modelByApiKey('news')?.id).toBe('m_1')
    expect(store.editable.value).toBe(true)
    expect(store.outOfSync.value).toBe(false)
    // Seeders not run here yet are pending while the files are in sync.
    expect(store.pending.value).toBe(2)
  })

  it('keeps the structure from being edited while changes are pending', async () => {
    operation.mockImplementation(async (name: string) => {
      if (name === 'schema.get') return schema
      if (name === 'schema.changes') return { changes: [{}], seeders: [{}] }

      return {
        environment: 'development',
        schemaEditing: 'open',
        editable: true,
        valid: true,
        inSync: false,
        seeders: 1,
      }
    })
    const store = useSchema()

    await store.load()

    expect(store.editable.value).toBe(false)
    expect(store.outOfSync.value).toBe(true)
    expect(store.pending.value).toBe(2)
  })

  it('loads the menu the person sees, and goes on without it', async () => {
    const visible = { items: [{ kind: 'model', model: 'm_1' }], other: [] }
    operation.mockImplementation(async (name: string) =>
      name === 'navigation.get' ? visible : name === 'schema.get' ? schema : { editable: true },
    )
    const store = useSchema()

    await store.load()

    expect(store.menu.value).toEqual(visible)

    operation.mockImplementation(async (name: string) => {
      if (name === 'navigation.get') throw new ApiError(500, {}, 'failed')

      return name === 'schema.get' ? schema : { editable: true }
    })
    await store.load()

    expect(store.menu.value).toBeNull()
    expect(store.modelById('m_1')).toBeDefined()
  })

  it('tells a model whose records a waiting migration changed', async () => {
    operation.mockImplementation(async (name: string) =>
      name === 'schema.get' ? { ...schema, migrating: ['m_1'] } : { editable: true },
    )
    const store = useSchema()
    await store.load()
    const model = store.modelById('m_1')

    expect(model && store.isMigrating(model)).toBe(true)
  })

  it("says which package a field type comes from, and nothing for the core's", async () => {
    operation.mockImplementation(async (name: string) =>
      name === 'schema.get'
        ? { ...schema, typeOrigins: { structuredText: 'pro', 'acme.rating': 'acme' } }
        : { editable: true },
    )
    const store = useSchema()
    await store.load()

    expect(store.typeOrigin('structuredText')).toBe('pro')
    expect(store.typeOrigin('acme.rating')).toBe('acme')
    expect(store.typeOrigin('text')).toBeNull()
  })

  it('keeps form models out of the content, and hides them while no package offers forms', async () => {
    const contact = { ...schema.models[0], id: 'm_2', apiKey: 'contact', kind: 'form' }
    const hero = { ...schema.models[0], id: 'm_3', apiKey: 'hero', kind: 'block' }
    operation.mockImplementation(async (name: string) =>
      name === 'schema.get'
        ? { ...schema, models: [...schema.models, contact, hero] }
        : { editable: true },
    )
    const store = useSchema()
    await store.load()

    expect(store.contentModels.value.map((model) => model.id)).toEqual(['m_1'])
    expect(store.formModels.value).toEqual([])
  })

  it('names the field being converted in a model', async () => {
    operation.mockImplementation(async (name: string) =>
      name === 'schema.get' ? schema : { editable: true },
    )
    const store = useSchema()
    await store.load()
    const model = store.modelById('m_1')

    expect(model && store.convertingField(model)?.label).toBe('Title')

    operation.mockImplementation(async (name: string) =>
      name === 'schema.get' ? { ...schema, converting: [] } : { editable: true },
    )
    await store.load()

    expect(model && store.convertingField(model)).toBeUndefined()
  })

  it('names the field of a block being converted in a model whose records hold the block', async () => {
    const news = schema.models[0]
    const block = { ...news, id: 'm_block', apiKey: 'hero', label: 'Hero', kind: 'block' }
    const holder = { ...news, id: 'm_page', apiKey: 'page', label: 'Pages', fields: [] }
    operation.mockImplementation(async (name: string) =>
      name === 'schema.get'
        ? {
            ...schema,
            models: [...schema.models, block, holder],
            converting: [{ modelId: 'm_page', fieldId: 'f_1', blockId: 'm_block' }],
          }
        : { editable: true },
    )
    const store = useSchema()
    await store.load()
    const page = store.modelById('m_page')
    const own = store.modelById('m_1')

    expect(page && store.convertingField(page)?.label).toBe('Title')
    expect(page && store.convertingBlock(page)?.label).toBe('Hero')
    expect(own && store.convertingBlock(own)).toBeUndefined()
  })

  it('treats a status the role may not read as not editable', async () => {
    operation.mockImplementation(async (name: string) => {
      if (name === 'schema.get') return schema
      throw new ApiError(403, {}, 'forbidden')
    })
    const store = useSchema()

    await store.load()

    expect(store.contentModels.value).toHaveLength(1)
    expect(store.editable.value).toBe(false)
  })

  it('forgets everything on reset', async () => {
    operation.mockImplementation(async (name: string) =>
      name === 'schema.get'
        ? schema
        : { environment: 'development', schemaEditing: 'open', editable: true },
    )
    const store = useSchema()
    await store.load()

    store.reset()

    expect(store.schema.value).toBeNull()
    expect(store.editable.value).toBe(false)
  })
})
