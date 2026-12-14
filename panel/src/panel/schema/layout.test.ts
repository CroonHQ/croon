import { describe, expect, it } from 'vitest'
import {
  addSection,
  containerOf,
  containersFor,
  itemsOf,
  layoutOf,
  moveItem,
  removeSection,
  siblingsOf,
  sectionsHolding,
  sectionPath,
  updateSection,
} from './layout'
import type { Field, LayoutItem, Model } from './types'

const field = (apiKey: string): Field => ({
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
})

const layout: LayoutItem[] = [
  'f_title',
  { id: 's_seo', kind: 'group', label: 'SEO', collapsed: true, items: ['f_seo'] },
  {
    id: 's_content',
    kind: 'tab',
    label: 'Content',
    items: ['f_body', { id: 's_author', kind: 'group', label: 'Author', items: ['f_author'] }],
  },
  { id: 's_extra', kind: 'tab', label: 'Extra', items: ['f_extra'] },
]

describe('layout', () => {
  it('reads the fields of a model without sections as its layout', () => {
    const model: Model = {
      id: 'm_news',
      apiKey: 'news',
      kind: 'collection',
      label: 'News',
      description: '',
      publicRead: false,
      fields: [field('title'), field('body')],
    }

    expect(layoutOf(model)).toEqual(['f_title', 'f_body'])
    expect(layoutOf({ ...model, layout })).toBe(layout)
  })

  it('finds containers and their items', () => {
    expect(containerOf(layout, 'f_title')).toBeNull()
    expect(containerOf(layout, 'f_author')).toBe('s_author')
    expect(containerOf(layout, 'f_missing')).toBeUndefined()
    expect(itemsOf(layout, null)).toEqual(layout.slice(0, 2))
    expect(itemsOf(layout, 's_content')).toHaveLength(2)
  })

  it('moves fields between containers, keeping top-level fields above the tabs', () => {
    expect(moveItem(layout, 'f_author', 's_seo', 0)).toMatchObject([
      'f_title',
      { id: 's_seo', items: ['f_author', 'f_seo'] },
      { id: 's_content', items: ['f_body', { id: 's_author', items: [] }] },
      { id: 's_extra' },
    ])
    expect(moveItem(layout, 'f_body', null, 99)).toMatchObject([
      'f_title',
      { id: 's_seo' },
      'f_body',
      { id: 's_content', items: [{ id: 's_author' }] },
      { id: 's_extra' },
    ])
    expect(moveItem(['a', 'b', 'c'], 'c', null, 0)).toEqual(['c', 'a', 'b'])
  })

  it('moves groups to the top level or into a tab, never into a group', () => {
    expect(moveItem(layout, 's_seo', 's_extra', 0)).toMatchObject([
      'f_title',
      { id: 's_content' },
      { id: 's_extra', items: [{ id: 's_seo', items: ['f_seo'] }, 'f_extra'] },
    ])
    expect(moveItem(layout, 's_author', null, 0)).toMatchObject([
      { id: 's_author', items: ['f_author'] },
      'f_title',
      { id: 's_seo' },
      { id: 's_content', items: ['f_body'] },
      { id: 's_extra' },
    ])
    expect(moveItem(layout, 's_author', 's_seo', 0)).toEqual(layout)
    expect(containersFor(layout, 's_seo')).toEqual([null, 's_content', 's_extra'])
    expect(containersFor(layout, 'f_title')).toEqual([
      null,
      's_seo',
      's_content',
      's_author',
      's_extra',
    ])
  })

  it('reorders tabs among themselves, after the top-level items', () => {
    expect(moveItem(layout, 's_extra', null, 0)).toMatchObject([
      'f_title',
      { id: 's_seo' },
      { id: 's_extra' },
      { id: 's_content' },
    ])
    expect(containersFor(layout, 's_extra')).toEqual([])
    expect(
      siblingsOf(layout, 's_extra').map((item) => (typeof item === 'string' ? item : item.id)),
    ).toEqual(['s_content', 's_extra'])
    expect(siblingsOf(layout, 'f_author')).toEqual(['f_author'])
    expect(containerOf(layout, 's_author')).toBe('s_content')
  })

  it('adds groups above the tabs or inside one, and tabs at the end', () => {
    const group = { kind: 'group' as const, label: 'New', items: [] }

    expect(addSection(layout, group)[2]).toEqual(group)
    expect(addSection(layout, group, 's_extra')[3]).toMatchObject({ items: ['f_extra', group] })
    expect(addSection(['a'], { kind: 'tab', label: 'Tab', items: [] })).toEqual([
      'a',
      { kind: 'tab', label: 'Tab', items: [] },
    ])
  })

  it('keeps the fields of a removed section', () => {
    expect(removeSection(layout, 's_author')[2]).toMatchObject({ items: ['f_body', 'f_author'] })
    expect(removeSection(layout, 's_content')).toMatchObject([
      'f_title',
      { id: 's_seo' },
      'f_body',
      { id: 's_author' },
      { id: 's_extra' },
    ])
  })

  it('renames sections and only lets groups start collapsed', () => {
    expect(updateSection(layout, 's_seo', { label: 'Search', collapsed: false })[1]).toEqual({
      id: 's_seo',
      kind: 'group',
      label: 'Search',
      collapsed: false,
      items: ['f_seo'],
    })
    expect(updateSection(layout, 's_extra', { label: 'More', collapsed: true })[3]).toEqual({
      id: 's_extra',
      kind: 'tab',
      label: 'More',
      items: ['f_extra'],
    })
  })

  it('sets, keeps, and takes away a group’s condition, never a tab’s', () => {
    const condition = { field: 'f_title', values: ['yes'] }
    const shown = updateSection(layout, 's_seo', { label: 'SEO', condition })

    expect(shown[1]).toEqual({
      id: 's_seo',
      kind: 'group',
      label: 'SEO',
      collapsed: true,
      condition,
      items: ['f_seo'],
    })
    expect(updateSection(shown, 's_seo', { label: 'Search' })[1]).toMatchObject({ condition })
    expect(updateSection(shown, 's_seo', { label: 'SEO', condition: null })[1]).not.toHaveProperty(
      'condition',
    )
    expect(updateSection(layout, 's_extra', { label: 'Extra', condition })[3]).not.toHaveProperty(
      'condition',
    )
  })

  it('finds where a section sits, as the server keys its errors', () => {
    const added = { kind: 'group' as const, label: 'New', items: [] }

    expect(sectionPath(layout, { kind: 'group', id: 's_seo', label: '', items: [] })).toBe(
      'layout.1',
    )
    expect(sectionPath(layout, { kind: 'group', id: 's_author', label: '', items: [] })).toBe(
      'layout.2.items.1',
    )
    expect(sectionPath(addSection(layout, added, 's_extra'), added)).toBe('layout.3.items.1')
    expect(sectionPath(layout, added)).toBeUndefined()
  })

  it('finds the sections holding fields with errors', () => {
    const fields = ['title', 'seo', 'body', 'author', 'extra'].map(field)

    expect([...sectionsHolding(layout, fields, ['author.ca', 'title'])]).toEqual([
      's_content',
      's_author',
    ])
    expect(sectionsHolding(layout, fields, ['authorName']).size).toBe(0)
  })
})
