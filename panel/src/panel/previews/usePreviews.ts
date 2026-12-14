import { readonly, ref } from 'vue'
import { operation } from '../../shared/api'

/** The site's preview route address; null while previews are off or not yet read. */
const entryUrl = ref<string | null>(null)
let loading: Promise<void> | null = null

async function read(): Promise<void> {
  try {
    entryUrl.value = (
      await operation<{ entryUrl: string | null }>('previews.settings.get')
    ).entryUrl
  } catch {
    // A role that cannot read the setting simply gets no preview button.
    entryUrl.value = null
  }
}

/**
 * Whether the site has a preview route, read once and shared by every
 * record editor. The Previews tab tells it when the address changes.
 */
export function usePreviews() {
  function load(): Promise<void> {
    loading ??= read()

    return loading
  }

  function set(value: string | null): void {
    entryUrl.value = value
    loading = Promise.resolve()
  }

  return { entryUrl: readonly(entryUrl), load, set }
}

/** Forgets the setting when the session ends, so the next person reads it again. */
export function forgetPreviewSettings(): void {
  entryUrl.value = null
  loading = null
}
