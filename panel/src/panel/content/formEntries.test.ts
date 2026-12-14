import { describe, expect, it } from 'vitest'
import type { Field, LayoutItem } from '../schema/types'
import { formEntries } from './formEntries'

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

const fields = ['title', 'url', 'seo', 'image'].map(field)
const items: LayoutItem[] = [
  'f_title',
  'f_url',
  'f_gone',
  { id: 's_seo', kind: 'group', label: 'SEO', items: ['f_seo', 'f_image'] },
]

const keysOf = (hidden?: ReadonlySet<string>) =>
  formEntries(items, fields, hidden).map((entry) =>
    'field' in entry ? entry.key : `${entry.key}(${entry.fields.map((item) => item.id).join()})`,
  )

describe('formEntries', () => {
  it('shows the fields and groups the model has', () => {
    expect(keysOf()).toEqual(['f_title', 'f_url', 's_seo(f_seo,f_image)'])
  })

  it('leaves out hidden fields and groups', () => {
    expect(keysOf(new Set(['f_url', 'f_image']))).toEqual(['f_title', 's_seo(f_seo)'])
    expect(keysOf(new Set(['s_seo', 'f_seo', 'f_image']))).toEqual(['f_title', 'f_url'])
  })
})
