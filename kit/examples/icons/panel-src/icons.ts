import { operation } from '@croon/panel'
import { ref } from 'vue'

/** An icon of the set, as `icons.list` and `icons.save` answer it. */
export interface Icon {
  name: string
  label: string
  svg: string
  updatedAt: string
}

/** An icon as an icon field holds it: its name and its markup. */
export interface IconValue {
  name: string
  svg: string
}

/** The set's settings, as `icons.settings.get` answers them. */
export interface IconSettings {
  previewSize: number
}

/** The set as the panel last read it, shared by the screen and every icon field. */
const icons = ref<Icon[] | null>(null)
const settings = ref<IconSettings>({ previewSize: 32 })
const failed = ref(false)
let reading: Promise<void> | null = null

/**
 * The icon set and its settings, read once and kept for the session;
 * `reload()` reads them again, as after a change. When Croon does not
 * answer, `failed` says so, and the next `useIcons()` or `reload()` tries
 * again.
 */
export function useIcons() {
  function reload(): Promise<void> {
    failed.value = false
    reading = Promise.all([
      operation<{ icons: Icon[] }>('icons.list'),
      operation<IconSettings>('icons.settings.get'),
    ]).then(
      ([list, current]) => {
        icons.value = list.icons
        settings.value = current
      },
      () => {
        failed.value = true
        reading = null
      },
    )

    return reading
  }

  if (reading === null) void reload()

  return { icons, settings, failed, reload }
}

/** The address of an icon's markup as an image, which never runs what the markup holds. */
export function iconSource(svg: string): string {
  return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(svg)}`
}
