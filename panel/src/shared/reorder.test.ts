import { describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { moveIndex, reorderStep, useKeyboardReorder } from './reorder'

describe('reorderStep', () => {
  it('picks an item up and drops it with Space or Enter', () => {
    expect(reorderStep(' ', false, 1, 3)).toEqual({ kind: 'pick' })
    expect(reorderStep('Enter', false, 1, 3)).toEqual({ kind: 'pick' })
    expect(reorderStep(' ', true, 1, 3)).toEqual({ kind: 'drop' })
    expect(reorderStep('Enter', true, 1, 3)).toEqual({ kind: 'drop' })
  })

  it('moves only an item that is picked up', () => {
    expect(reorderStep('ArrowDown', false, 1, 3)).toBeUndefined()
    expect(reorderStep('Escape', false, 1, 3)).toBeUndefined()
    expect(reorderStep('ArrowDown', true, 1, 3)).toEqual({ kind: 'move', to: 2 })
    expect(reorderStep('ArrowRight', true, 1, 3)).toEqual({ kind: 'move', to: 2 })
    expect(reorderStep('ArrowUp', true, 1, 3)).toEqual({ kind: 'move', to: 0 })
    expect(reorderStep('ArrowLeft', true, 1, 3)).toEqual({ kind: 'move', to: 0 })
    expect(reorderStep('Home', true, 2, 3)).toEqual({ kind: 'move', to: 0 })
    expect(reorderStep('End', true, 0, 3)).toEqual({ kind: 'move', to: 2 })
  })

  it('stops at both ends and ignores other keys', () => {
    expect(reorderStep('ArrowUp', true, 0, 3)).toBeUndefined()
    expect(reorderStep('ArrowDown', true, 2, 3)).toBeUndefined()
    expect(reorderStep('Home', true, 0, 3)).toBeUndefined()
    expect(reorderStep('a', true, 1, 3)).toBeUndefined()
  })

  it('puts the item back with Escape', () => {
    expect(reorderStep('Escape', true, 1, 3)).toEqual({ kind: 'cancel' })
  })
})

describe('moveIndex', () => {
  it('moves an item without changing the original', () => {
    const items = ['a', 'b', 'c']

    expect(moveIndex(items, 0, 2)).toEqual(['b', 'c', 'a'])
    expect(moveIndex(items, 2, 0)).toEqual(['c', 'a', 'b'])
    expect(moveIndex(items, 1, 9)).toEqual(['a', 'c', 'b'])
    expect(items).toEqual(['a', 'b', 'c'])
  })
})

function key(name: string): KeyboardEvent {
  return new KeyboardEvent('keydown', { key: name, cancelable: true })
}

/** A list of letters reordered from the keyboard, as a component would. */
function letters() {
  let items = ['a', 'b', 'c']
  const focus = vi.fn()
  const drop = vi.fn()
  const reorder = useKeyboardReorder({
    position: (item) => ({ index: items.indexOf(item), count: items.length }),
    name: (item) => item.toUpperCase(),
    move: (item, index) => {
      items = moveIndex(items, items.indexOf(item), index)
    },
    drop,
    focus,
  })

  return { reorder, focus, drop, items: () => items }
}

describe('useKeyboardReorder', () => {
  it('moves a picked item, announces each step, and keeps its handle focused', async () => {
    const { reorder, focus, drop, items } = letters()

    await reorder.onKeydown(key(' '), 'a')
    expect(reorder.picked.value).toBe('a')
    expect(reorder.announcement.value).toContain('A picked up, at position 1 of 3')

    const down = key('ArrowDown')
    await reorder.onKeydown(down, 'a')
    expect(down.defaultPrevented).toBe(true)
    expect(items()).toEqual(['b', 'a', 'c'])
    expect(reorder.announcement.value).toBe('A moved to position 2 of 3.')
    expect(focus).toHaveBeenCalledWith('a')

    await reorder.onKeydown(key('Enter'), 'a')
    expect(reorder.picked.value).toBeNull()
    expect(drop).toHaveBeenCalledWith('a')
    expect(reorder.announcement.value).toBe('A dropped at position 2 of 3.')
  })

  it('puts the item back with Escape, without letting a dialog see the key', async () => {
    const { reorder, drop, items } = letters()

    await reorder.onKeydown(key('Enter'), 'b')
    await reorder.onKeydown(key('End'), 'b')
    expect(items()).toEqual(['a', 'c', 'b'])

    const escape = key('Escape')
    const stop = vi.spyOn(escape, 'stopPropagation')
    await reorder.onKeydown(escape, 'b')
    expect(stop).toHaveBeenCalled()
    expect(items()).toEqual(['a', 'b', 'c'])
    expect(reorder.picked.value).toBeNull()
    expect(drop).not.toHaveBeenCalled()
    expect(reorder.announcement.value).toBe('B put back at position 2 of 3.')
  })

  it('drops the item where it is when focus leaves its handle', async () => {
    const { reorder, drop, items } = letters()

    await reorder.onKeydown(key(' '), 'c')
    await reorder.onKeydown(key('ArrowUp'), 'c')
    reorder.onBlur('c')
    await nextTick()

    expect(items()).toEqual(['a', 'c', 'b'])
    expect(reorder.picked.value).toBeNull()
    expect(drop).toHaveBeenCalledWith('c')
  })

  it('leaves keys alone while nothing is picked up', async () => {
    const { reorder, items } = letters()
    const down = key('ArrowDown')

    await reorder.onKeydown(down, 'a')
    expect(down.defaultPrevented).toBe(false)
    expect(items()).toEqual(['a', 'b', 'c'])
  })
})
