import { inject, onBeforeUnmount, provide, ref, watch, type InjectionKey, type Ref } from 'vue'

/**
 * Whether a screen covers the whole page with a modal layer of its own,
 * such as the record editor's details drawer on narrow screens. The shell
 * (`AppShell`) then makes its page, top bar included, inert, as it does for
 * its own menu, so focus never reaches what sits behind the layer.
 */
const pageCoverKey: InjectionKey<Ref<boolean>> = Symbol('pageCover')

/** Gives the shell's page a flag that screens raise while they cover it. */
export function providePageCover(): Ref<boolean> {
  const covered = ref(false)
  provide(pageCoverKey, covered)

  return covered
}

/** Covers the shell's page while `active` is true, and stops when the screen goes. */
export function usePageCover(active: () => boolean): void {
  const covered = inject(pageCoverKey, null)

  if (!covered) return

  watch(active, (value) => (covered.value = value), { immediate: true })
  onBeforeUnmount(() => (covered.value = false))
}
