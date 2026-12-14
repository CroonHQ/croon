import { ref, watch, type Ref } from 'vue'

/**
 * One of a few `choices` this browser keeps, such as the order of a list,
 * in local storage under `key`. A stored value that is no longer a choice
 * (from an earlier version) is ignored. Without storage (private browsing,
 * blocked site data) it starts from `initial` and lasts for the visit.
 */
export function useStoredChoice<T extends string>(
  key: string,
  choices: readonly T[],
  initial: T,
): Ref<T> {
  const choice = ref(initial) as Ref<T>

  try {
    const stored = localStorage.getItem(key)
    const known = choices.find((item) => item === stored)

    if (known !== undefined) choice.value = known
  } catch {
    // No storage: keep the initial value.
  }

  watch(choice, (value) => {
    try {
      localStorage.setItem(key, value)
    } catch {
      // No storage: the choice lasts for this visit only.
    }
  })

  return choice
}
