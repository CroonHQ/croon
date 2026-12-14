import {
  computed,
  inject,
  onBeforeUnmount,
  onMounted,
  provide,
  ref,
  type InjectionKey,
  type WritableComputedRef,
} from 'vue'
import { onBeforeRouteLeave, onBeforeRouteUpdate, type RouteLocationNormalized } from 'vue-router'

/**
 * Registers a form shown over the guarded page, such as the record drawer,
 * whose unsaved values leaving the page would lose too. Called during the
 * form's setup; it stops counting once unmounted.
 */
const nestedFormKey: InjectionKey<(unsaved: () => boolean) => void> = Symbol('nestedForm')

/**
 * Whether a navigation stays on the same screen and changes only its query,
 * such as the tab a settings page shows (`?tab=site`): nothing is left.
 */
export function onlyQueryChanged(
  to: Pick<RouteLocationNormalized, 'path'>,
  from: Pick<RouteLocationNormalized, 'path'>,
): boolean {
  return to.path === from.path
}

/**
 * Asks before a form with unsaved changes is left: its own (`unsaved`) or
 * those of a form shown over it (`useNestedUnsaved`). Navigation inside the
 * panel waits until the person answers `asking`, a dialog's open state:
 * `leave()` goes on, closing the dialog stays. Closing or reloading the
 * browser tab gets the browser's own prompt instead, since a page cannot
 * show its own there. A change of the query alone, such as a tab or the
 * sidebar's link back to the same page, never asks. Navigation the page
 * starts itself, such as moving a new record to its own address once
 * saved, goes through `pass()`, which never asks.
 */
export function useLeaveGuard(unsaved: () => boolean): {
  asking: WritableComputedRef<boolean>
  leave: () => void
  pass: <T>(navigation: () => Promise<T>) => Promise<T>
} {
  const open = ref(false)
  const nested = new Set<() => boolean>()
  let passing = false
  let answer: ((leave: boolean) => void) | null = null

  provide(nestedFormKey, (check) => {
    nested.add(check)
    onBeforeUnmount(() => nested.delete(check))
  })

  function hasUnsaved(): boolean {
    return unsaved() || [...nested].some((check) => check())
  }

  function settle(leave: boolean): void {
    open.value = false
    answer?.(leave)
    answer = null
  }

  function guard(): boolean | Promise<boolean> {
    if (passing || !hasUnsaved()) return true

    // A second navigation while asking replaces the first, which stays.
    answer?.(false)

    return new Promise((resolve) => {
      answer = resolve
      open.value = true
    })
  }

  function warn(event: BeforeUnloadEvent): void {
    if (hasUnsaved()) event.preventDefault()
  }

  async function pass<T>(navigation: () => Promise<T>): Promise<T> {
    passing = true

    try {
      return await navigation()
    } finally {
      passing = false
    }
  }

  onBeforeRouteLeave(guard)
  onBeforeRouteUpdate((to, from) => (onlyQueryChanged(to, from) ? true : guard()))
  onMounted(() => window.addEventListener('beforeunload', warn))
  onBeforeUnmount(() => window.removeEventListener('beforeunload', warn))

  return {
    asking: computed({
      get: () => open.value,
      set: (next) => {
        if (!next) settle(false)
      },
    }),
    leave: () => settle(true),
    pass,
  }
}

/**
 * Makes the unsaved values of a form shown over a guarded page count when
 * that page is left; outside one, it does nothing.
 */
export function useNestedUnsaved(unsaved: () => boolean): void {
  inject(nestedFormKey, null)?.(unsaved)
}
