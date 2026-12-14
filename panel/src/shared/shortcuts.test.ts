import { describe, expect, it } from 'vitest'
import { isApplePlatform, matchesShortcut, shortcutAria, shortcutLabel } from './shortcuts'

function press(init: KeyboardEventInit): KeyboardEvent {
  return new KeyboardEvent('keydown', init)
}

describe('matchesShortcut', () => {
  it('accepts ⌘ and Ctrl with the key', () => {
    expect(matchesShortcut(press({ key: 's', metaKey: true }), 's')).toBe(true)
    expect(matchesShortcut(press({ key: 'S', ctrlKey: true }), 's')).toBe(true)
    expect(matchesShortcut(press({ key: '\\', ctrlKey: true }), '\\')).toBe(true)
  })

  it('accepts the key code on layouts where the character differs', () => {
    expect(matchesShortcut(press({ key: 'ç', code: 'Backslash', metaKey: true }), '\\')).toBe(true)
  })

  it('ignores held keys and keys pressed while composing text', () => {
    expect(matchesShortcut(press({ key: 's', metaKey: true, repeat: true }), 's')).toBe(false)
    expect(matchesShortcut(press({ key: 's', ctrlKey: true, isComposing: true }), 's')).toBe(false)
  })

  it('ignores the key alone and other modifiers', () => {
    expect(matchesShortcut(press({ key: 's' }), 's')).toBe(false)
    expect(matchesShortcut(press({ key: 's', metaKey: true, shiftKey: true }), 's')).toBe(false)
    expect(matchesShortcut(press({ key: '.', metaKey: true }), 's')).toBe(false)
  })
})

describe('shortcut labels', () => {
  it('names the modifier of the system', () => {
    expect(isApplePlatform('MacIntel')).toBe(true)
    expect(isApplePlatform('Win32')).toBe(false)
    expect(shortcutLabel('s', true)).toBe('⌘S')
    expect(shortcutLabel('.', false)).toBe('Ctrl+.')
    expect(shortcutAria('\\')).toBe('Meta+\\ Control+\\')
    expect(shortcutAria('.')).toBe('Meta+. Control+.')
    expect(shortcutAria('s')).toBe('Meta+S Control+S')
  })
})
