import { onBeforeUnmount, ref, watchEffect } from 'vue'

const title = ref('')

/**
 * The name of what a screen shows when the route alone cannot tell, such as
 * the title of the record being edited. The top bar ends its breadcrumbs
 * with it.
 */
export function usePageTitle() {
  return title
}

/** Sets the page title from `source` while the calling component is mounted. */
export function providePageTitle(source: () => string): void {
  watchEffect(() => {
    title.value = source()
  })

  onBeforeUnmount(() => {
    title.value = ''
  })
}
