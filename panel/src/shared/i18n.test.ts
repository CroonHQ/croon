import { afterEach, describe, expect, it } from 'vitest'
import { browserLocale, i18n, isLocale, localeName, setLocale } from './i18n'

describe('browserLocale', () => {
  it('takes the first browser language the interface speaks, by its primary subtag', () => {
    expect(browserLocale(['ca-ES', 'en-US'])).toBe('ca')
    expect(browserLocale(['nl-NL', 'pt-BR', 'en'])).toBe('pt')
    expect(browserLocale(['EN-gb'])).toBe('en')
  })

  it('falls back to English', () => {
    expect(browserLocale(['nl', 'sv'])).toBe('en')
    expect(browserLocale([])).toBe('en')
  })
})

describe('localeName', () => {
  it('names each language in itself', () => {
    expect(localeName('en')).toBe('English')
    expect(localeName('ca')).toBe('Català')
    expect(localeName('es')).toBe('Español')
    expect(localeName('fr')).toBe('Français')
    expect(localeName('it')).toBe('Italiano')
    expect(localeName('de')).toBe('Deutsch')
    expect(localeName('pt')).toBe('Português')
  })
})

describe('setLocale', () => {
  afterEach(() => setLocale('en'))

  it('shows the interface in the language, marks the page, and remembers it', () => {
    setLocale('es')

    expect(i18n.global.t('panel.nav.content')).toBe('Contenido')
    expect(document.documentElement.lang).toBe('es')
    expect(localStorage.getItem('croon.language')).toBe('es')
  })

  it('knows only the interface languages', () => {
    expect(isLocale('ca')).toBe(true)
    expect(isLocale('fr')).toBe(true)
    expect(isLocale('nl')).toBe(false)
    expect(isLocale(null)).toBe(false)
  })
})
