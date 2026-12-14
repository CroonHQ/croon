import { beforeAll, describe, expect, it } from 'vitest'
import { registries } from '../registries'
import type { Condition, Field, LayoutItem, Model } from '../schema/types'
import { hiddenIds, withFailingShown } from './conditions'

function field(apiKey: string, extra: Partial<Field> = {}): Field {
  return {
    id: `f_${apiKey}`,
    apiKey,
    type: 'text',
    label: apiKey,
    required: false,
    localized: false,
    default: null,
    settings: {},
    validations: {},
    presentation: { help: '', placeholder: '', editor: 'input', width: 100 },
    ...extra,
  }
}

const when = (controller: string, ...values: (string | boolean)[]): Condition => ({
  field: `f_${controller}`,
  values,
})

function model(fields: Field[], layout?: LayoutItem[]): Model {
  return {
    id: 'm_link',
    apiKey: 'link',
    kind: 'block',
    label: 'Link',
    description: '',
    publicRead: false,
    fields,
    ...(layout ? { layout } : {}),
  }
}

/** The calls the test interpreter answered, as `field:locale`. */
const asked: string[] = []

describe('hiddenIds', () => {
  const link = model([
    field('kind', { type: 'select' }),
    field('url', { condition: when('kind', 'external') }),
    field('page', { condition: when('kind', 'internal') }),
  ])

  it('hides nothing without an interpreter', () => {
    expect(hiddenIds(link, { kind: 'external' }, null)).toEqual(new Set())
  })

  describe('with an interpreter', () => {
    beforeAll(() => {
      // Shows its target while the controller holds one of the values; no value counts as false.
      registries.fieldConditions.add({
        shows: (condition, _model, valueOf, locale) => {
          asked.push(`${condition.field}:${locale ?? '-'}`)

          return condition.values.includes((valueOf(condition.field) ?? false) as string | boolean)
        },
      })
    })

    it('hides the fields whose condition does not show them', () => {
      expect(hiddenIds(link, { kind: 'external' }, null)).toEqual(new Set(['f_page']))
      expect(hiddenIds(link, { kind: 'internal' }, null)).toEqual(new Set(['f_url']))
      expect(hiddenIds(link, {}, null)).toEqual(new Set(['f_url', 'f_page']))
    })

    it('hides a group and every field it holds', () => {
      const card = model(
        [field('linked', { type: 'boolean' }), field('url'), field('label')],
        [
          'f_linked',
          {
            id: 's_link',
            kind: 'group',
            label: 'Link',
            condition: when('linked', true),
            items: ['f_url', 'f_label'],
          },
        ],
      )

      expect(hiddenIds(card, { linked: false }, null)).toEqual(
        new Set(['s_link', 'f_url', 'f_label']),
      )
      expect(hiddenIds(card, { linked: true }, null)).toEqual(new Set())
    })

    it('hides what a hidden field controls, through fields and groups', () => {
      const chain = model(
        [
          field('linked', { type: 'boolean' }),
          field('kind', { type: 'select' }),
          field('url', { condition: when('kind', 'external') }),
        ],
        [
          'f_linked',
          {
            id: 's_link',
            kind: 'group',
            label: 'Link',
            condition: when('linked', true),
            items: ['f_kind'],
          },
          'f_url',
        ],
      )

      // The kind still says external, but its group is hidden, and so is the URL.
      expect(hiddenIds(chain, { linked: false, kind: 'external' }, null)).toEqual(
        new Set(['s_link', 'f_kind', 'f_url']),
      )
      expect(hiddenIds(chain, { linked: true, kind: 'external' }, null)).toEqual(new Set())
    })

    it('reads a translated controller in the language shown', () => {
      const page = model([
        field('linked', { type: 'boolean', localized: true }),
        field('url', { localized: true, condition: when('linked', true) }),
        field('note', { condition: when('linked', true) }),
      ])
      const values = { linked: { en: true, ca: false } }

      asked.length = 0

      expect(hiddenIds(page, values, 'en')).toEqual(new Set())
      expect(hiddenIds(page, values, 'ca')).toEqual(new Set(['f_url', 'f_note']))
      // A translated target is worked out in the language; a shared one, once.
      expect(asked).toEqual(['f_linked:en', 'f_linked:-', 'f_linked:ca', 'f_linked:-'])
    })

    it('shows a target whose controller has a missing type, as the server does', () => {
      const link = model([
        field('kind', { type: 'acme.choice' }),
        field('url', { condition: when('kind', 'external') }),
      ])

      expect(hiddenIds(link, { kind: 'internal' }, null)).toEqual(new Set(['f_url']))
      expect(hiddenIds(link, { kind: 'internal' }, null, ['acme.choice'])).toEqual(new Set())
    })

    it('stops at a cycle the server would refuse', () => {
      const loop = model([
        field('a', { condition: when('b', 'x') }),
        field('b', { condition: when('a', 'x') }),
      ])

      expect(hiddenIds(loop, { a: 'x', b: 'x' }, null)).toEqual(new Set())
    })
  })
})

describe('withFailingShown', () => {
  const card = model(
    [field('linked', { type: 'boolean' }), field('url', { localized: true }), field('label')],
    ['f_linked', { id: 's_link', kind: 'group', label: 'Link', items: ['f_url', 'f_label'] }],
  )
  const hidden = new Set(['s_link', 'f_url', 'f_label'])

  it('keeps a hidden field with an error in view, with the group holding it', () => {
    expect(withFailingShown(card, hidden, ['url.ca'])).toEqual(new Set(['f_label']))
    expect(withFailingShown(card, hidden, ['label'])).toEqual(new Set(['f_url']))
  })

  it('leaves the hidden fields as they are without their errors', () => {
    expect(withFailingShown(card, hidden, [])).toEqual(hidden)
    expect(withFailingShown(card, hidden, ['linked', 'urls'])).toEqual(hidden)
  })
})
