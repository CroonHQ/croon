import { nextTick, ref } from 'vue'
import { i18n } from './i18n'

/** What a key does to an item being reordered from the keyboard. */
export type ReorderStep =
  { kind: 'pick' } | { kind: 'drop' } | { kind: 'cancel' } | { kind: 'move'; to: number }

/**
 * The step a key takes on the item at `index` of `count` items: Space or
 * Enter picks it up and drops it, the arrow keys, Home, and End move it
 * while it is picked up, and Escape puts it back. Undefined for keys that do
 * nothing, including moves past either end.
 */
export function reorderStep(
  key: string,
  picked: boolean,
  index: number,
  count: number,
): ReorderStep | undefined {
  if (key === ' ' || key === 'Enter') return { kind: picked ? 'drop' : 'pick' }
  if (!picked) return undefined
  if (key === 'Escape') return { kind: 'cancel' }

  const targets: Record<string, number> = {
    ArrowUp: index - 1,
    ArrowLeft: index - 1,
    ArrowDown: index + 1,
    ArrowRight: index + 1,
    Home: 0,
    End: count - 1,
  }
  const to = targets[key]

  if (to === undefined || to < 0 || to >= count || to === index) return undefined

  return { kind: 'move', to }
}

/** A copy of `items` with the item at `from` moved to `to`. */
export function moveIndex<T>(items: readonly T[], from: number, to: number): T[] {
  const next = [...items]
  const [moved] = next.splice(from, 1)

  if (moved === undefined) return next

  next.splice(Math.max(0, Math.min(to, next.length)), 0, moved)

  return next
}

/** Where an item is among the items it moves with. */
export interface ReorderPosition {
  index: number
  count: number
}

export interface KeyboardReorderOptions {
  position(key: string): ReorderPosition | undefined
  /** The item's name, in what is announced. */
  name(key: string): string
  /** Shows the item at `index` among its siblings while it is picked up. */
  move(key: string, index: number): void
  /** Keeps the item where it was dropped. */
  drop?(key: string): void | Promise<void>
  /** Returns the item to `index`, where it was picked up; by default with `move`. */
  cancel?(key: string, index: number): void
  /** Focuses the item's handle again once it has moved. */
  focus(key: string): void
}

/**
 * Reordering from the keyboard, for every list that drags: the item's drag
 * handle is a button; Space or Enter picks the item up, the arrow keys (and
 * Home and End) move it, Space or Enter drops it, and Escape puts it back.
 * Leaving the handle drops the item where it is. Each step is announced in
 * `announcement`, for a polite live region.
 */
export function useKeyboardReorder(options: KeyboardReorderOptions) {
  const { t } = i18n.global
  const picked = ref<string | null>(null)
  const announcement = ref('')
  let origin = 0
  /** Set while a moved handle is focused again, so its blur does not drop it. */
  let refocusing = false

  async function refocus(key: string): Promise<void> {
    refocusing = true
    await nextTick()
    options.focus(key)
    refocusing = false
  }

  function announce(key: string, message: string): void {
    const position = options.position(key)

    announcement.value = t(message, {
      name: options.name(key),
      position: (position?.index ?? 0) + 1,
      total: position?.count ?? 0,
    })
  }

  async function finish(key: string): Promise<void> {
    picked.value = null
    announce(key, 'panel.reorder.dropped')
    await options.drop?.(key)
  }

  async function onKeydown(event: KeyboardEvent, key: string): Promise<void> {
    const position = options.position(key)

    if (!position) return

    // Another item was picked up: that one stays where it is.
    if (picked.value !== null && picked.value !== key) await finish(picked.value)

    const step = reorderStep(event.key, picked.value === key, position.index, position.count)

    // Keys that would move past an end are kept from scrolling the page.
    if (picked.value === key && event.key.startsWith('Arrow')) event.preventDefault()
    if (!step) return

    event.preventDefault()
    // Escape puts the item back without closing the dialog around it.
    event.stopPropagation()

    switch (step.kind) {
      case 'pick':
        picked.value = key
        origin = position.index
        announce(key, 'panel.reorder.picked')
        break
      case 'move':
        options.move(key, step.to)
        announce(key, 'panel.reorder.moved')
        await refocus(key)
        break
      case 'drop':
        await finish(key)
        break
      case 'cancel':
        picked.value = null

        if (options.cancel) options.cancel(key, origin)
        else options.move(key, origin)

        announce(key, 'panel.reorder.cancelled')
        await refocus(key)
        break
    }
  }

  /** Focus left the handle: the item stays where it is. */
  function onBlur(key: string): void {
    if (!refocusing && picked.value === key) void finish(key)
  }

  return { picked, announcement, onKeydown, onBlur }
}
