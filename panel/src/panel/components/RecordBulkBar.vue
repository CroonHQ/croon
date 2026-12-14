<script setup lang="ts">
import { BadgeCheck, Copy, DatabaseMinus, DatabaseZap, EyeOff, Send, Trash2 } from '@lucide/vue'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import { useSession } from '../auth/session'
import { bulkActions, runPerRecord, type BulkAction } from '../content/bulkActions'
import { useInitialData } from '../content/useInitialData'
import type { EditorRecord } from '../content/types'
import { allSamples } from '../samples/keepSamples'
import { useKeepSamples } from '../samples/useKeepSamples'
import type { Model } from '../schema/types'
import { useToasts } from '../toasts'
import ActionMenu, { type ActionMenuItem } from './ActionMenu.vue'
import BulkBar from './BulkBar.vue'

/**
 * What can be done to the records ticked in a list, in a `BulkBar`: only the actions the
 * person may take on all of them, each run as one engine operation per
 * record; unpublishing and deleting ask first. Duplicating one record
 * opens its copy; with several, the copies join the list. On narrow
 * screens the actions show their icons alone, so the bar stays one row. Those who manage the
 * schema can also mark them as initial data, or take the mark off, and those
 * who may edit the records keep samples as real content, asking first. The
 * list keeps the bar while an action runs, and `finished` names the
 * records it did not reach, so they stay ticked.
 */
const MESSAGES: Record<BulkAction, { done: string; stopped: string }> = {
  publish: { done: 'panel.pending.publishedCount', stopped: 'panel.pending.stopped' },
  unpublish: {
    done: 'panel.records.bulk.unpublished',
    stopped: 'panel.records.bulk.unpublishedStopped',
  },
  duplicate: {
    done: 'panel.records.bulk.duplicated',
    stopped: 'panel.records.bulk.duplicatedStopped',
  },
  delete: { done: 'panel.records.bulk.deleted', stopped: 'panel.records.bulk.deletedStopped' },
}

const props = defineProps<{
  model: Model
  records: readonly EditorRecord[]
}>()

const busy = defineModel<boolean>('busy', { required: true })
const emit = defineEmits<{ clear: []; finished: [remaining: string[]] }>()

const { t } = useI18n()
const router = useRouter()
const session = useSession()
const toasts = useToasts()

const confirming = ref<'unpublish' | 'delete' | 'keep' | null>(null)
const progress = ref<{ done: number; total: number } | null>(null)

const actions = computed(() =>
  bulkActions(props.records, {
    publish: session.canContent(props.model.id, 'publish'),
    create: session.canContent(props.model.id, 'create'),
    delete: session.canContent(props.model.id, 'delete'),
  }),
)
const count = computed(() => props.records.length)
const initialData = useInitialData()
const keepSamples = useKeepSamples()
const canKeep = computed(
  () => session.canContent(props.model.id, 'edit') && allSamples(props.records),
)
const shownProgress = computed(
  () => progress.value ?? initialData.progress.value ?? keepSamples.progress.value,
)
const initialDataItems = computed<ActionMenuItem<'mark' | 'unmark'>[]>(() => [
  { key: 'mark', label: t('panel.records.initialData.mark'), icon: DatabaseZap },
  { key: 'unmark', label: t('panel.records.initialData.unmark'), icon: DatabaseMinus },
])

/** Marks the ticked records as initial data, or takes the mark off. */
async function runInitialData(key: 'mark' | 'unmark'): Promise<void> {
  busy.value = true
  const remaining = await initialData.run(
    props.records.map((record) => record.id),
    key === 'mark',
  )
  busy.value = false
  emit('finished', remaining)
}

/** Keeps the ticked samples as real content. */
async function keep(): Promise<void> {
  const ids = props.records.map((record) => record.id)

  confirming.value = null
  busy.value = true
  const done = await keepSamples.keep(ids)
  busy.value = false
  emit(
    'finished',
    ids.filter((id) => !done.includes(id)),
  )
}

/** Runs the action on the ticked records and says how it went. */
async function run(action: BulkAction): Promise<void> {
  const ids = props.records.map((record) => record.id)

  confirming.value = null
  busy.value = true

  const copies: string[] = []
  const { done, invalid, skipped, locked, failed } = await runPerRecord(
    ids,
    async (id) => {
      const result = await operation<{ record?: { id: string } }>(`records.${action}`, { id })

      if (action === 'duplicate' && result.record) copies.push(result.record.id)
    },
    (handled, total) => {
      progress.value = { done: handled, total }
    },
  )
  progress.value = null

  // The copy of a single record is what the person works on next; the bar
  // stays busy until its page opens, so a second click makes no second copy.
  if (action === 'duplicate' && ids.length === 1 && copies[0] !== undefined) {
    toasts.show(t('panel.toasts.recordDuplicated'))
    const failure = await router.push({
      name: 'record',
      params: { model: props.model.apiKey, id: copies[0] },
    })
    busy.value = false

    // The person stays on the list: it shows the copy.
    if (failure) emit('finished', [])

    return
  }

  busy.value = false

  const messages = MESSAGES[action]
  const parts = [t(messages.done, { n: done.length }, done.length)]

  if (invalid.length > 0) {
    parts.push(t('panel.pending.refusedCount', { n: invalid.length }, invalid.length))
  }
  if (skipped.length > 0) {
    parts.push(t('panel.pending.skippedCount', { n: skipped.length }, skipped.length))
  }
  if (locked.length > 0) {
    parts.push(t('panel.records.bulk.lockedCount', { n: locked.length }, locked.length))
  }

  // Error only when nothing was done; a partial result is a warning.
  toasts.show(
    failed ? t(messages.stopped, { n: done.length }, done.length) : parts.join(', '),
    done.length === 0 ? 'error' : failed || parts.length > 1 ? 'warning' : 'success',
  )

  emit(
    'finished',
    ids.filter((id) => !done.includes(id)),
  )
}
</script>

<template>
  <BulkBar
    :label="t('panel.records.bulk.label')"
    :count="count"
    :progress="shownProgress"
    :busy="busy"
    :note="
      actions.length === 0 && !canKeep && !initialData.allowed.value && !busy
        ? t('panel.records.bulk.noCommonAction')
        : ''
    "
    @clear="emit('clear')"
  >
    <AppTooltip v-if="actions.includes('publish')" :text="t('panel.records.publish')">
      <AppButton variant="secondary" :disabled="busy" @click="run('publish')">
        <AppIcon :icon="Send" />
        <span class="bulk-bar__name">{{ t('panel.records.publish') }}</span>
      </AppButton>
    </AppTooltip>
    <AppTooltip v-if="actions.includes('unpublish')" :text="t('panel.records.unpublish')">
      <AppButton variant="secondary" :disabled="busy" @click="confirming = 'unpublish'">
        <AppIcon :icon="EyeOff" />
        <span class="bulk-bar__name">{{ t('panel.records.unpublish') }}</span>
      </AppButton>
    </AppTooltip>
    <AppTooltip v-if="actions.includes('duplicate')" :text="t('panel.records.duplicate')">
      <AppButton variant="secondary" :disabled="busy" @click="run('duplicate')">
        <AppIcon :icon="Copy" />
        <span class="bulk-bar__name">{{ t('panel.records.duplicate') }}</span>
      </AppButton>
    </AppTooltip>
    <AppTooltip v-if="canKeep" :text="t('panel.samples.keep.action')">
      <AppButton variant="secondary" :disabled="busy" @click="confirming = 'keep'">
        <AppIcon :icon="BadgeCheck" />
        <span class="bulk-bar__name">{{ t('panel.samples.keep.action') }}</span>
      </AppButton>
    </AppTooltip>
    <AppTooltip v-if="actions.includes('delete')" :text="t('panel.records.delete')">
      <AppButton variant="danger" :disabled="busy" @click="confirming = 'delete'">
        <AppIcon :icon="Trash2" />
        <span class="bulk-bar__name">{{ t('panel.records.delete') }}</span>
      </AppButton>
    </AppTooltip>
    <ActionMenu
      v-if="initialData.allowed.value"
      :label="t('panel.records.initialData.bulkMenu')"
      :items="initialDataItems"
      :disabled="busy"
      @select="runInitialData"
    />
    <ConfirmDialog
      :open="confirming === 'unpublish'"
      :title="t('panel.records.bulk.unpublishTitle', { n: count }, count)"
      :action="t('panel.records.unpublish')"
      tone="neutral"
      @update:open="confirming = null"
      @confirm="run('unpublish')"
    >
      <p>{{ t('panel.records.bulk.unpublishText', { n: count }, count) }}</p>
    </ConfirmDialog>
    <ConfirmDialog
      :open="confirming === 'keep'"
      :title="t('panel.samples.keep.title', { n: count }, count)"
      :action="t('panel.samples.keep.action')"
      tone="neutral"
      @update:open="confirming = null"
      @confirm="keep"
    >
      <p>{{ t('panel.samples.keep.text', { n: count }, count) }}</p>
    </ConfirmDialog>
    <ConfirmDialog
      :open="confirming === 'delete'"
      :title="t('panel.records.bulk.deleteTitle', { n: count }, count)"
      :action="t('panel.records.bulk.deleteAction', { n: count }, count)"
      @update:open="confirming = null"
      @confirm="run('delete')"
    >
      <p>{{ t('panel.records.bulk.deleteText', { n: count }, count) }}</p>
      <p>{{ t('panel.confirm.permanent') }}</p>
    </ConfirmDialog>
  </BulkBar>
</template>
