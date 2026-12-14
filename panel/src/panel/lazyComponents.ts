import { defineComponent, h, shallowRef, type Component } from 'vue'

/**
 * Components that load together, in their own chunk, the first time a
 * screen needs them, yet render at once: the screen's route awaits
 * `load()` with the screen (`screens.ts`), so unlike
 * `defineAsyncComponent` their first render is never empty. The
 * registries point at them, so registering when the panel starts loads
 * none of them.
 */
export function lazyComponents<T extends Record<string, Component>>(loader: () => Promise<T>) {
  const loaded = shallowRef<T>()

  return {
    async load(): Promise<void> {
      loaded.value ??= await loader()
    },
    /** A component that stands for `name` and renders it once loaded, passing everything on. */
    component(name: keyof T & string): Component {
      return defineComponent({
        name: `Lazy${name}`,
        inheritAttrs: false,
        setup(_, { attrs, slots }) {
          return () => (loaded.value ? h(loaded.value[name] as Component, attrs, slots) : null)
        },
      })
    },
  }
}
