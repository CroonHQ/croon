import { onScopeDispose, ref, watch, type Ref } from 'vue'

/**
 * Follows `flag` but turns on only once it has stayed on for `delay`
 * milliseconds, and turns off at once. Loading placeholders use it so a fast
 * reply never makes them flash.
 */
export function useDelayedFlag(flag: Ref<boolean>, delay = 150): Ref<boolean> {
  const delayed = ref(false)
  let timer: ReturnType<typeof setTimeout> | undefined

  watch(
    flag,
    (on) => {
      clearTimeout(timer)

      if (!on) {
        delayed.value = false

        return
      }

      timer = setTimeout(() => {
        delayed.value = true
      }, delay)
    },
    { immediate: true },
  )

  onScopeDispose(() => clearTimeout(timer))

  return delayed
}
