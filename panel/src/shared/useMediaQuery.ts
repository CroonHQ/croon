import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue'

/** Whether a media query matches, kept up to date while the component is mounted. */
export function useMediaQuery(query: string): Ref<boolean> {
  const list = window.matchMedia?.(query)
  const matches = ref(list?.matches === true)

  function update(): void {
    matches.value = list?.matches === true
  }

  onMounted(() => list?.addEventListener('change', update))
  onBeforeUnmount(() => list?.removeEventListener('change', update))

  return matches
}
