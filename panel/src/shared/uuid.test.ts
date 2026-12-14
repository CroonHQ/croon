import { describe, expect, it } from 'vitest'
import { randomUuid, type RandomSource } from './uuid'

const V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/

describe('randomUuid', () => {
  it('uses randomUUID where the page has it', () => {
    const secure: RandomSource = {
      getRandomValues: (array) => array,
      randomUUID: () => 'given',
    }

    expect(randomUuid(secure)).toBe('given')
  })

  it('makes a version 4 UUID from random bytes on pages without randomUUID', () => {
    const insecure: RandomSource = { getRandomValues: crypto.getRandomValues.bind(crypto) }
    const ids = new Set(Array.from({ length: 50 }, () => randomUuid(insecure)))

    expect(ids.size).toBe(50)
    for (const id of ids) expect(id).toMatch(V4)
  })

  it('sets the version and variant bits whatever the bytes', () => {
    const ones: RandomSource = {
      getRandomValues: (array) => {
        if (array instanceof Uint8Array) array.fill(0xff)

        return array
      },
    }

    expect(randomUuid(ones)).toBe('ffffffff-ffff-4fff-bfff-ffffffffffff')
  })
})
