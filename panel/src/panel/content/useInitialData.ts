import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useSession } from '../auth/session'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { initialDataMessage, setInitialData } from './initialData'

/**
 * Marking several records as initial data from a list, or taking the mark
 * off: whether the person may (it needs `schema.manage`, open schema
 * editing, and nothing pending, as schema edits do), the progress while it
 * runs, and a toast that says how it went.
 */
export function useInitialData() {
  const { t } = useI18n()
  const session = useSession()
  const schema = useSchema()
  const toasts = useToasts()

  const allowed = computed(() => session.can('schema.manage') && schema.editable.value)
  const progress = ref<{ done: number; total: number } | null>(null)

  /** Marks or unmarks `ids`, and returns the ones it did not reach. */
  async function run(ids: readonly string[], marking: boolean): Promise<string[]> {
    const result = await setInitialData(ids, marking, (handled, total) => {
      progress.value = { done: handled, total }
    })
    const message = initialDataMessage(result, marking)

    toasts.show(
      message.keys
        .map(([key, count]) => t(key, { n: count }, count))
        .concat(message.reason === null ? [] : [t(`panel.reasons.${message.reason}`)])
        .join(message.stopped ? ' ' : ', '),
      message.tone,
    )
    progress.value = null

    return ids.filter((id) => !result.done.includes(id))
  }

  return { allowed, progress, run }
}
