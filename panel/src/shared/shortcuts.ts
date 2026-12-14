import { onBeforeUnmount, onMounted } from 'vue'

/** Keys the panel binds with ⌘ (Apple) or Ctrl (other systems). */
export type ShortcutKey = 's' | '\\' | '.'

const CODES: Record<ShortcutKey, string> = { s: 'KeyS', '\\': 'Backslash', '.': 'Period' }

/**
 * Whether a key press is ⌘ or Ctrl plus `key`. Both modifiers work on every
 * system; the key code covers layouts where the character differs.
 */
export function matchesShortcut(event: KeyboardEvent, key: ShortcutKey): boolean {
  if (!(event.metaKey || event.ctrlKey) || event.altKey || event.shiftKey) return false
  if (event.repeat || event.isComposing) return false

  return event.key.toLowerCase() === key || event.code === CODES[key]
}

/** Whether the person uses an Apple system, where shortcuts use ⌘. */
export function isApplePlatform(platform = navigator.platform): boolean {
  return /mac|iphone|ipad|ipod/i.test(platform)
}

/** How to show a shortcut next to its action: `⌘S` or `Ctrl+S`. */
export function shortcutLabel(key: ShortcutKey, apple = isApplePlatform()): string {
  return apple ? `⌘${key.toUpperCase()}` : `Ctrl+${key.toUpperCase()}`
}

/** The `aria-keyshortcuts` value of a shortcut, written with key values. */
export function shortcutAria(key: ShortcutKey): string {
  const name = key.toUpperCase()

  return `Meta+${name} Control+${name}`
}

/** Whether a modal dialog is open: the screen behind it takes no shortcuts. */
function dialogOpen(): boolean {
  return (
    document.querySelector(
      ':is([role="dialog"], [role="alertdialog"])[aria-modal="true"][data-state="open"]',
    ) !== null
  )
}

/**
 * Runs `handler` on ⌘ or Ctrl plus `key` while the component is mounted and
 * no modal dialog is open.
 */
export function useShortcut(key: ShortcutKey, handler: () => void): void {
  function onKeydown(event: KeyboardEvent): void {
    if (!matchesShortcut(event, key) || dialogOpen()) return

    event.preventDefault()
    handler()
  }

  onMounted(() => window.addEventListener('keydown', onKeydown))
  onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown))
}
