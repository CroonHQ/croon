import { describe, expect, it } from 'vitest'
import { formatJson, isHexColor, isLocation, locationFrom, parseJsonText } from './values'

describe('parseJsonText', () => {
  it.each([
    ['{"a": [1, 2]}', { kind: 'value', value: { a: [1, 2] } }],
    ['false', { kind: 'value', value: false }],
    ['  ', { kind: 'empty' }],
    ['null', { kind: 'empty' }],
    ['{a: 1}', { kind: 'invalid' }],
  ])('reads %j', (text, result) => {
    expect(parseJsonText(text)).toEqual(result)
  })

  it('formats values for editing', () => {
    expect(formatJson({ a: [1] })).toBe('{\n  "a": [\n    1\n  ]\n}')
    expect(formatJson(null)).toBe('')
  })
})

describe('isHexColor', () => {
  it('accepts eight digits only with alpha', () => {
    expect(isHexColor('#A1b2C3', false)).toBe(true)
    expect(isHexColor('#a1b2c3ff', false)).toBe(false)
    expect(isHexColor('#a1b2c3ff', true)).toBe(true)
    expect(isHexColor('a1b2c3', true)).toBe(false)
  })
})

describe('locationFrom', () => {
  it.each([
    ['41.39', '2.17', { latitude: 41.39, longitude: 2.17 }],
    ['', ' ', null],
    ['41.39', '', undefined],
    ['91', '0', undefined],
    ['0', '-181', undefined],
    ['abc', '1', undefined],
  ])('reads %j and %j', (latitude, longitude, location) => {
    expect(locationFrom(latitude, longitude)).toEqual(location)
  })

  it('recognises stored locations', () => {
    expect(isLocation({ latitude: 1, longitude: 2 })).toBe(true)
    expect(isLocation({ latitude: 1 })).toBe(false)
  })
})
