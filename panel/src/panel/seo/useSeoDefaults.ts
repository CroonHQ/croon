import { readonly, ref } from 'vue'
import { operation } from '../../shared/api'
import { EMPTY_DEFAULTS, type SeoDefaults } from './seo'

/** How `seo.defaults.get` and `seo.defaults.update` answer. */
export interface SeoDefaultsAnswer {
  defaults: SeoDefaults
  /** Whether search engines keep the site out of their results now. */
  noIndex: boolean
  environment: 'development' | 'staging' | 'production'
}

const answer = ref<SeoDefaultsAnswer | null>(null)
let loading: Promise<SeoDefaultsAnswer> | null = null

/**
 * The project's SEO defaults, shared by the panel: read once for the
 * previews of SEO fields, and changed in Settings › SEO.
 */
export function useSeoDefaults() {
  function load(): Promise<SeoDefaultsAnswer> {
    loading ??= operation<SeoDefaultsAnswer>('seo.defaults.get')
      .then((loaded) => (answer.value = loaded))
      .finally(() => {
        loading = null
      })

    return loading
  }

  return {
    answer: readonly(answer),
    /** Reads them unless they have been read already. */
    ensure: () => (answer.value ? Promise.resolve(answer.value) : load()),
    load,
    update: async (input: Partial<Record<keyof SeoDefaults, unknown>>) => {
      answer.value = await operation<SeoDefaultsAnswer>('seo.defaults.update', input)

      return answer.value
    },
    defaults: () => answer.value?.defaults ?? EMPTY_DEFAULTS,
  }
}
