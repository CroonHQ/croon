import { describe, expect, it } from 'vitest'
import { fieldTypes } from './fieldTypes'
import {
  fieldFamilies,
  fieldVariants,
  familyColor,
  searchFamilies,
  variantOf,
  variantsFor,
  variantText,
} from './fieldVariants'

describe('field variants', () => {
  it('groups every core type in families', () => {
    expect(fieldFamilies().map((family) => family.name)).toEqual([
      'text',
      'number',
      'choice',
      'date',
      'links',
      'media',
      'blocks',
      'other',
    ])
    expect(new Set(fieldVariants().map((variant) => variant.type))).toEqual(
      new Set(fieldTypes().map((type) => type.name)),
    )
    expect(new Set(fieldVariants().map((variant) => variant.name)).size).toBe(
      fieldVariants().length,
    )
  })

  it.each([
    ['text', {}, 'singleLine'],
    ['longText', { format: 'plain' }, 'longText'],
    ['longText', {}, 'longText'],
    ['longText', { format: 'markdown', toolbar: ['bold'] }, 'markdown'],
    ['longText', { format: 'html', toolbar: [] }, 'html'],
    ['number', { integer: true }, 'integer'],
    ['number', { integer: false }, 'decimal'],
    ['dateTime', { includeTime: false }, 'date'],
    ['dateTime', { includeTime: true }, 'dateTime'],
    ['relations', { models: ['m_a'] }, 'relations'],
    ['slug', { source: 'f_a' }, 'slug'],
    ['color', { alpha: true }, 'color'],
    ['location', {}, 'location'],
    ['json', {}, 'json'],
    ['media', { kinds: ['image', 'document'] }, 'media'],
    ['gallery', { kinds: ['image'] }, 'gallery'],
    ['blocks', { models: ['m_a'] }, 'modularContent'],
    ['blocks', { models: ['m_a'], single: true, max: 1 }, 'singleBlock'],
    ['seo', { titleLimit: 70 }, 'seo'],
  ] as const)('names a %s field with %j after %s', (type, settings, name) => {
    expect(variantOf(type, settings).name).toBe(name)
  })

  it('leaves SEO out of block models, which describe no page', () => {
    expect(variantsFor('collection')).toEqual(fieldVariants())
    expect(variantsFor('block').map((variant) => variant.type)).not.toContain('seo')
    expect(variantsFor('block')).toHaveLength(fieldVariants().length - 1)
  })

  it('offers the types allowed only in forms to form models alone', () => {
    // A package's file field would be one; any type stands in for it here.
    const lists = { formTypes: ['text', 'email'], formOnlyTypes: ['email'] }

    expect(variantsFor('form', lists).map((variant) => variant.type)).toContain('email')
    expect(variantsFor('collection', lists).map((variant) => variant.type)).not.toContain('email')
    expect(variantsFor('block', lists).map((variant) => variant.type)).not.toContain('email')
    expect(variantsFor('collection', lists)).toHaveLength(fieldVariants().length - 1)
  })

  it('offers form models only the types that fit forms, with the settings that do', () => {
    const formTypes = ['text', 'longText', 'number', 'boolean', 'dateTime', 'email']
    const names = variantsFor('form', { formTypes, formOnlyTypes: [] }).map(
      (variant) => variant.name,
    )

    expect(names).toEqual([
      'singleLine',
      'longText',
      'integer',
      'decimal',
      'boolean',
      'date',
      'dateTime',
      'email',
    ])
    expect(names).not.toContain('markdown')
    expect(names).not.toContain('html')
  })

  it('colors a variant after its family', () => {
    expect(familyColor(variantOf('json', {}))).toBe('cyan')
    expect(familyColor(variantOf('number', { integer: true }))).toBe('green')
    expect(familyColor(variantOf('blocks', {}))).toBe('indigo')
  })

  it('reads the texts of the core’s variants from the panel’s strings, and a package’s from its own', () => {
    const json = variantOf('json', {})

    expect(variantText(json, 'label')).toBe('panel.fieldVariants.json.label')
    expect(
      variantText({ ...json, name: 'acme.rating', messages: 'acme.variants.rating' }, 'hint'),
    ).toBe('acme.variants.rating.hint')
  })

  it('finds variants by their texts, leaving out families without one', () => {
    const texts = (variant: { name: string }) =>
      variant.name === 'dateTime' ? ['Data i hora', 'Un moment concret.'] : [variant.name]
    const found = searchFamilies(fieldFamilies(), 'HORA', texts)

    expect(found.map((family) => family.name)).toEqual(['date'])
    expect(found[0]?.variants.map((variant) => variant.name)).toEqual(['dateTime'])
    expect(searchFamilies(fieldFamilies(), '', texts)).toEqual(fieldFamilies())
    expect(searchFamilies(fieldFamilies(), 'nothing like this', texts)).toEqual([])
  })
})
