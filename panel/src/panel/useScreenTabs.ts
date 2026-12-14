import { computed, reactive, watch, type ComputedRef, type WritableComputedRef } from 'vue'
import { useI18n } from 'vue-i18n'
import { useSession } from './auth/session'
import { visibleTabs } from './navigation'
import { screenTabs, type ScreenTab } from './registries'
import { useRouteTab } from './useRouteTab'

/** The tabs of a screen as `useScreenTabs` gives them. */
export interface ScreenTabs {
  /** The tab shown, kept in the address (`?tab=`). */
  tab: WritableComputedRef<string>
  /** The registered tabs the person's permissions open, in order. */
  shown: ComputedRef<ScreenTab[]>
  /** What `AppTabs` lists: each tab's label, and whether it holds unsaved changes. */
  tabs: ComputedRef<{ value: string; label: string; changed: boolean }[]>
  /** Whether a tab has shown yet: each loads the first time it shows. */
  opened: (value: string) => boolean
  /** Records what a tab tells with its `changed` event. */
  markChanged: (value: string, changed: boolean) => void
}

/**
 * The tabs of a screen that gathers several and keeps them mounted
 * (General, Updates): those the person's permissions open, the one shown,
 * which have shown so far, so a tab loads only once someone opens it, and
 * which hold unsaved changes, as a tab may tell by emitting
 * `changed: [boolean]`, so its label carries the dot.
 */
export function useScreenTabs(screen: string): ScreenTabs {
  const { t } = useI18n()
  const session = useSession()

  const registered = screenTabs(screen)
  const values = computed(() => visibleTabs(registered, session.can))
  const tab = useRouteTab(() => values.value)
  const shown = computed(() => registered.filter((item) => values.value.includes(item.value)))
  const opened = reactive(new Set<string>())
  const changed = reactive(new Set<string>())

  watch(tab, (value) => opened.add(value), { immediate: true })

  return {
    tab,
    shown,
    tabs: computed(() =>
      shown.value.map((item) => ({
        value: item.value,
        label: t(item.label),
        changed: changed.has(item.value),
      })),
    ),
    opened: (value) => opened.has(value),
    markChanged: (value, isChanged) => {
      if (isChanged) changed.add(value)
      else changed.delete(value)
    },
  }
}
