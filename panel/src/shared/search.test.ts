import { describe, expect, it } from 'vitest'
import { foldForSearch, matchesSearch } from './search'

describe('search', () => {
  it('folds case, accents, and surrounding spaces', () => {
    expect(foldForSearch('  Ubicació Àrea ')).toBe('ubicacio area')
  })

  it('matches when every word appears in one of the texts', () => {
    const texts = ['Data i hora', 'Un moment concret, amb l’hora.']

    expect(matchesSearch('', texts)).toBe(true)
    expect(matchesSearch('DATA', texts)).toBe(true)
    expect(matchesSearch('hora data', texts)).toBe(true)
    expect(matchesSearch('concret', texts)).toBe(true)
    expect(matchesSearch('data color', texts)).toBe(false)
  })
})
