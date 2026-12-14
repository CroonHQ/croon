import { describe, expect, it } from 'vitest'
import { textChange } from './textChange'

describe('textChange', () => {
  it.each([
    ['a word here', 'a **word** here', { start: 2, end: 6, text: '**word**' }],
    ['a **word** here', 'a word here', { start: 2, end: 10, text: 'word' }],
    ['ab', 'a', { start: 1, end: 2, text: '' }],
    ['one\ntwo', '- one\n- two', { start: 0, end: 4, text: '- one\n- ' }],
    ['same', 'same', { start: 4, end: 4, text: '' }],
    ['', '---\n\n', { start: 0, end: 0, text: '---\n\n' }],
  ])('turns %j into %j', (before, after, change) => {
    const result = textChange(before, after)

    expect(result).toEqual(change)
    expect(before.slice(0, result.start) + result.text + before.slice(result.end)).toBe(after)
  })
})
