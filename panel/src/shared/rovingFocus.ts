import { ref } from 'vue'

/** Which arrow keys move: left and right only (a toolbar), or all four (a grid of choices). */
export type RovingOrientation = 'horizontal' | 'both'

/**
 * The index a key moves to among `count` items from `current`, wrapping at
 * both ends; undefined for keys that do not move.
 */
export function rovingIndex(
  key: string,
  current: number,
  count: number,
  orientation: RovingOrientation,
): number | undefined {
  const forward = orientation === 'both' ? ['ArrowRight', 'ArrowDown'] : ['ArrowRight']
  const backward = orientation === 'both' ? ['ArrowLeft', 'ArrowUp'] : ['ArrowLeft']

  if (count === 0) return undefined
  if (forward.includes(key)) return (current + 1) % count
  if (backward.includes(key)) return (current - 1 + count) % count
  if (key === 'Home') return 0
  if (key === 'End') return count - 1

  return undefined
}

/**
 * A roving tab index: a group of controls is one stop for Tab, and arrow
 * keys, Home, and End move between them. Controls carry `data-roving`, take
 * `tabindex(index)`, and call `focused(index)` on focus; the group handles
 * `keydown`.
 */
export function useRovingFocus(orientation: RovingOrientation) {
  const active = ref(0)

  function tabindex(index: number): 0 | -1 {
    return index === active.value ? 0 : -1
  }

  function focused(index: number): void {
    active.value = index
  }

  function onKeydown(event: KeyboardEvent): void {
    const group = event.currentTarget as HTMLElement
    const items = [...group.querySelectorAll<HTMLElement>('[data-roving]')]
    const current = items.indexOf(document.activeElement as HTMLElement)
    const next =
      current === -1 ? undefined : rovingIndex(event.key, current, items.length, orientation)

    if (next === undefined) return

    event.preventDefault()
    active.value = next
    items[next]?.focus()
  }

  return { tabindex, focused, onKeydown }
}
