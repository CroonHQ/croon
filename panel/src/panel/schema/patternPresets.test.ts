import { describe, expect, it } from 'vitest'
import { PATTERN_PRESETS } from './patternPresets'

const examples: Record<string, { valid: string[]; invalid: string[] }> = {
  lettersDigits: { valid: ['Abc123'], invalid: ['abc-1', 'a b', ''] },
  slug: { valid: ['my-first-post', 'post2'], invalid: ['My-post', '-post', 'post-', 'a--b'] },
  digits: { valid: ['0042'], invalid: ['4.2', 'x'] },
  noSpaces: { valid: ['a-b_c'], invalid: ['a b', ''] },
}

describe('PATTERN_PRESETS', () => {
  it.each(PATTERN_PRESETS)('$key matches whole values only', ({ key, regex }) => {
    const pattern = new RegExp(regex, 'u')

    for (const value of examples[key]?.valid ?? []) expect(pattern.test(value)).toBe(true)
    for (const value of examples[key]?.invalid ?? []) expect(pattern.test(value)).toBe(false)
  })
})
