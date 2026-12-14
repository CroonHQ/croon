import { watchPostEffect, type Ref } from 'vue'

/** The custom property `AppTabs` reads for how far from the top its row sticks. */
export const STICKY_TABS_TOP = '--sticky-tabs-top'

/**
 * Keeps the tabs of a form from sticking under another sticky row above them,
 * such as a record's languages. Sets `--sticky-tabs-top` on `owner`, which
 * holds both, to the height of the row `row()` returns, and follows the row
 * as it changes size. Without a row, the tabs stick at the very top.
 */
export function useStickyTabsOffset(
  owner: Ref<HTMLElement | null>,
  row: () => Element | null | undefined,
): void {
  watchPostEffect((onCleanup) => {
    const target = owner.value
    const element = row()

    if (!target || !element) return

    const apply = (): void =>
      target.style.setProperty(STICKY_TABS_TOP, `${element.getBoundingClientRect().height}px`)
    const observer = new ResizeObserver(apply)

    apply()
    observer.observe(element)
    onCleanup(() => {
      observer.disconnect()
      target.style.removeProperty(STICKY_TABS_TOP)
    })
  })
}
