import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import { useToasts } from '../toasts'
import { keepInBatches, type KeepResult } from './keepSamples'

/**
 * Keeping samples as real content, one from its own page or several from a
 * list: the progress while it runs, and a toast that says how it went.
 */
export function useKeepSamples() {
  const { t } = useI18n()
  const toasts = useToasts()
  const progress = ref<{ done: number; total: number } | null>(null)

  /** Keeps `ids`, and returns the ones it kept. */
  async function keep(ids: readonly string[]): Promise<string[]> {
    const { done, skipped, failed } = await keepInBatches(
      ids,
      async (batch) =>
        (await operation<{ results: KeepResult[] }>('samples.keep', { ids: batch })).results,
      (handled, total) => {
        progress.value = { done: handled, total }
      },
    )
    progress.value = null

    // A record kept alone is named as such; of several, the toast counts those kept.
    const parts = [
      ids.length === 1 && done.length === 1
        ? t('panel.samples.keep.doneOne')
        : t('panel.samples.keep.done', { n: done.length }, done.length),
    ]

    if (skipped.length > 0) {
      parts.push(t('panel.pending.skippedCount', { n: skipped.length }, skipped.length))
    }

    // Error only when nothing was done; a partial result is a warning.
    toasts.show(
      failed ? t('panel.samples.keep.stopped', { n: done.length }, done.length) : parts.join(', '),
      done.length === 0 ? 'error' : failed || skipped.length > 0 ? 'warning' : 'success',
    )

    return done
  }

  return { progress, keep }
}
