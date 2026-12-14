import { describe, expect, it } from 'vitest'
import { toApiKey } from './apiKey'

describe('toApiKey', () => {
  it.each([
    ['Imatge principal', 'imatgePrincipal'],
    ['Títol', 'titol'],
    ['SEO description (160)', 'seoDescription160'],
    ['  2 columns  ', 'columns'],
    ['', ''],
  ])('turns %j into %j', (label, apiKey) => {
    expect(toApiKey(label)).toBe(apiKey)
  })
})
