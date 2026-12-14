import { ref, watch, type Ref } from 'vue'

/**
 * A yes or no preference of this browser, such as a collapsed sidebar, kept
 * in local storage under `key`. Without storage (private browsing, blocked
 * site data) it starts from `initial` and lasts for the visit.
 */
export function useStoredFlag(key: string, initial: boolean): Ref<boolean> {
  const flag = ref(initial)

  try {
    const stored = localStorage.getItem(key)

    if (stored === 'true' || stored === 'false') flag.value = stored === 'true'
  } catch {
    // No storage: keep the initial value.
  }

  watch(flag, (value) => {
    try {
      localStorage.setItem(key, String(value))
    } catch {
      // No storage: the choice lasts for this visit only.
    }
  })

  return flag
}
