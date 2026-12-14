import { describe, expect, it } from 'vitest'
import { choiceOf, EXAMPLE_CHOICE, startOf } from './startChoice'

describe('startChoice', () => {
  it('names what the installation starts with as one value', () => {
    expect(choiceOf(false, null)).toBeNull()
    expect(choiceOf(false, 'revista.zip')).toBe('revista.zip')
    expect(choiceOf(true, null)).toBe(EXAMPLE_CHOICE)
  })

  it('splits a value into the form fields, so the example and a package never go together', () => {
    expect(startOf(null)).toEqual({ example: false, file: null })
    expect(startOf('revista.zip')).toEqual({ example: false, file: 'revista.zip' })
    expect(startOf(EXAMPLE_CHOICE)).toEqual({ example: true, file: null })
  })

  it('keeps a value through the round trip', () => {
    for (const choice of [null, 'revista.zip', EXAMPLE_CHOICE]) {
      const { example, file } = startOf(choice)

      expect(choiceOf(example, file)).toBe(choice)
    }
  })
})
