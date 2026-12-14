import { describe, expect, it } from 'vitest'
import { withFieldValue } from './recordContext'

describe('withFieldValue', () => {
  const title = { apiKey: 'title', localized: true }
  const price = { apiKey: 'price', localized: false }

  it('sets a translated field in one language, keeping the others', () => {
    const values = { title: { en: 'Hello', ca: 'Hola' }, price: 3 }

    expect(withFieldValue(values, title, 'ca', 'Bon dia')).toEqual({
      title: { en: 'Hello', ca: 'Bon dia' },
      price: 3,
    })
    expect(values.title.ca).toBe('Hola')
  })

  it('starts the languages of a translated field that has none', () => {
    expect(withFieldValue({}, title, 'es', 'Hola')).toEqual({ title: { es: 'Hola' } })
    expect(withFieldValue({ title: null }, title, 'es', 'Hola')).toEqual({ title: { es: 'Hola' } })
  })

  it('sets the one value of a shared field, whatever the language', () => {
    expect(withFieldValue({ price: 3 }, price, 'ca', 4)).toEqual({ price: 4 })
  })
})
