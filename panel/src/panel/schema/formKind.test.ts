import { afterEach, describe, expect, it, vi } from 'vitest'
import { registries } from '../registries'
import { inArea, isShownKind, MODEL_KIND_ICONS, modelKinds, requestedKind } from './modelKinds'
import type { Model, ModelKind } from './types'
import { useSchema } from './useSchema'

const operation = vi.hoisted(() => vi.fn())

vi.mock('../../shared/api', async (original) => ({
  ...(await original<typeof import('../../shared/api')>()),
  operation,
}))

// A package that offers forms registers their kind, as Pro does.
registries.modelKinds.add({
  kind: 'form',
  icon: MODEL_KIND_ICONS.form,
  label: 'panel.kinds.form',
  hint: 'panel.kindHints.form',
})

const model = (kind: ModelKind, id = `m_${kind}`): Model => ({
  id,
  apiKey: id,
  kind,
  label: id,
  description: '',
  publicRead: false,
  fields: [],
})

describe('the form kind, once a package registers it', () => {
  afterEach(() => {
    operation.mockReset()
    useSchema().reset()
  })

  it('is offered after the core’s kinds', () => {
    expect(modelKinds().map((entry) => entry.kind)).toEqual(['collection', 'singleton', 'form'])
  })

  it('is not asked for on the models page, as forms have their own', () => {
    expect(requestedKind('form')).toBeUndefined()
  })

  it('lists form models on their own page', () => {
    expect(isShownKind('form')).toBe(true)
    expect(inArea(model('form'), 'forms')).toBe(true)
    expect(inArea(model('form'), 'models')).toBe(false)
  })

  it('keeps form models out of the content, and lists them apart', async () => {
    operation.mockImplementation(async (name: string) => {
      if (name === 'schema.get') {
        return {
          hash: 'h',
          locales: [],
          models: [model('collection'), model('form', 'm_contact'), model('block')],
          converting: [],
          migrating: [],
          missingTypes: [],
          typeOrigins: {},
        }
      }

      return name === 'schema.status' ? { valid: true, inSync: true, seeders: 0 } : null
    })
    const schema = useSchema()

    await schema.load()

    expect(schema.contentModels.value.map((entry) => entry.id)).toEqual(['m_collection'])
    expect(schema.formModels.value.map((entry) => entry.id)).toEqual(['m_contact'])
  })
})
