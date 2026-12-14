import { ref, toValue, watch, type MaybeRefOrGetter, type Ref } from 'vue'

/**
 * Which folders of the sidebar's menu are open, by folder ID, for one
 * person in this browser: kept in local storage under `key`, which names
 * the person (none keeps it for the visit only, as in the editor's
 * preview). A folder nobody opened or closed yet follows the menu
 * (`collapsed`).
 */
export function useFolderState(key: MaybeRefOrGetter<string | null>): {
  isOpen(id: string, collapsed: boolean): boolean
  toggle(id: string, collapsed: boolean): void
  state: Ref<Record<string, boolean>>
} {
  const state = ref<Record<string, boolean>>(read(toValue(key)))

  watch(
    () => toValue(key),
    (current) => {
      state.value = read(current)
    },
  )

  function isOpen(id: string, collapsed: boolean): boolean {
    return state.value[id] ?? !collapsed
  }

  function toggle(id: string, collapsed: boolean): void {
    state.value = { ...state.value, [id]: !isOpen(id, collapsed) }

    const storageKey = toValue(key)

    if (storageKey === null) return

    try {
      localStorage.setItem(storageKey, JSON.stringify(state.value))
    } catch {
      // No storage: the choice lasts for this visit only.
    }
  }

  return { isOpen, toggle, state }
}

function read(key: string | null): Record<string, boolean> {
  if (key === null) return {}

  try {
    const stored: unknown = JSON.parse(localStorage.getItem(key) ?? '{}')

    if (stored === null || typeof stored !== 'object' || Array.isArray(stored)) return {}

    return Object.fromEntries(
      Object.entries(stored).filter(
        (entry): entry is [string, boolean] => typeof entry[1] === 'boolean',
      ),
    )
  } catch {
    return {}
  }
}
