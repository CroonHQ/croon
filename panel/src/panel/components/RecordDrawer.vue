<script setup lang="ts">
import { WRITE_LOCKS } from '../schema/conversion'
import { ExternalLink, Send } from '@lucide/vue'
import { computed, nextTick, provide, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppDialog from '../../shared/components/AppDialog.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import PanelTabs from '../../shared/components/PanelTabs.vue'
import StatusBadge from '../../shared/components/StatusBadge.vue'
import { FIELDS, firstFocusable } from '../../shared/focus'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useStickyTabsOffset } from '../../shared/useStickyTabsOffset'
import { useSession } from '../auth/session'
import { displayLocale, localesOf, newRecordLocales } from '../content/recordLocales'
import { publishAction } from '../content/publishAction'
import { recordTitle } from '../content/recordTitle'
import { recordDrawerKey } from '../content/relations'
import { recordConflict, recordHolder, type RecordConflict } from '../content/recordConflict'
import type { EditorRecord } from '../content/types'
import { changedKeys, isKeyInLocale, snapshot } from '../content/unsavedChanges'
import { isSection, layoutOf, sectionsOf, sectionsHolding } from '../schema/layout'
import { refreshPreview } from '../content/recordPreviews'
import type { Field, Model, Section } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useFormErrors } from '../useFormErrors'
import { useNestedUnsaved } from '../useLeaveGuard'
import { recordSession, type RecordHold, type RecordSessionProps } from '../registries'
import RecordConflictNotice from './RecordConflictNotice.vue'
import RecordForm from './RecordForm.vue'
import { startingValue } from '../schema/fieldTypes'

/**
 * A record of `model` in a drawer beside the record being edited, for a
 * relation field: a new one to link (no `recordId`), or a linked one to
 * edit (`recordId`). It shows the model's whole form, with its layout and
 * the record's languages (for a new record, those its model starts records
 * with). Save draft saves it; Publish (Save and publish for a new record)
 * also publishes it, which needs its required values, as on its own page,
 * and neither works while a field of the model is being converted. The
 * record is handed over (`saved`) as soon as it is saved, so a new record
 * is linked even when publishing is refused, and a linked one shows its new
 * title and status; the drawer then stays open with the errors. A linked
 * record that cannot be read shows why, with Retry, and Remove from this
 * field when it no longer exists (`remove`); the drawer never offers to
 * save it, so it can never create another record. Closing
 * with unsaved values asks before discarding them. "Open full page" opens
 * a linked record's own page in a new tab, so nothing unsaved here or
 * underneath is lost. The record being edited stays as it is underneath,
 * unsaved edits included. Relation fields inside the drawer only choose
 * existing records, so drawers never stack. It opens only for records the
 * person may create or edit; values of languages they may not edit are
 * read-only, and Publish shows only to roles that publish. Unsaved changes
 * show as in the record editor: in the status of a saved record, on Save
 * draft, and as dots on the language and field tabs and groups holding
 * them. A model that publishes on save has one Save button, which saves and
 * publishes in one step; when a required value is missing, the record is
 * still handed over and the drawer stays open with what is missing.
 * Leaving the page underneath, or closing the browser tab, with unsaved
 * values here asks first, as the record editor does for its own.
 */
const props = defineProps<{
  model: Model
  /** The linked record to edit; without it, the drawer creates one. */
  recordId?: string
}>()

const open = defineModel<boolean>('open', { required: true })
const emit = defineEmits<{
  /** The record as just saved: link it, or show its new state once linked. */
  saved: [record: EditorRecord]
  /** The linked record no longer exists: take it out of the field. */
  remove: [id: string]
}>()

provide(recordDrawerKey, false)

const { t } = useI18n()
const router = useRouter()
const session = useSession()
const schema = useSchema()
const { message, errors, capture, clear, report, fieldError } = useFormErrors((key) =>
  props.model.fields.some((field) => field.apiKey === key.split('.')[0]),
)

/** The record as last read or saved; null for a new one until it is first saved. */
const current = ref<EditorRecord | null>(null)
/**
 * Where the form stands: a new record is ready at once; a linked one is
 * ready once read, and otherwise `missing` (deleted since) or `failed`.
 */
const state = ref<'loading' | 'ready' | 'missing' | 'failed'>(
  props.recordId === undefined ? 'ready' : 'loading',
)
const loading = computed(() => state.value === 'loading')
const showSkeleton = useDelayedFlag(loading)
/** What keeps the form read only while someone else edits the record (`RecordSession`). */
const hold = ref<RecordHold | null>(null)
/** The error a write refused for someone else's lock showed, which the hold's notice replaces. */
let lockRefusal = ''
/** A save refused because someone saved the record after the form read it, and whether it was to publish. */
const conflict = ref<{ found: RecordConflict; publish: boolean } | null>(null)
/** The field being converted, which keeps the model's records from being written. */
const convertingField = computed(() => schema.convertingField(props.model))
/** The block model that field belongs to, when the records hold its blocks. */
const convertingBlock = computed(() => schema.convertingBlock(props.model))
const migrating = computed(() => schema.isMigrating(props.model))
const locked = computed(
  () =>
    state.value !== 'ready' ||
    convertingField.value !== undefined ||
    migrating.value ||
    hold.value !== null,
)
/** Whether the person's role publishes records of the model; the server checks it again. */
const canPublish = computed(() => session.canContent(props.model.id, 'publish'))
/** One Save that publishes too, for a model without drafts. */
const savesAndPublishes = computed(() => props.model.publishOnSave === true && canPublish.value)

/** Whether the person may change `field` in the language shown: shared values need every language. */
function editable(field: Field): boolean {
  return hold.value === null && session.canEditLocale(field.localized ? locale.value : null)
}
const fields = useTemplateRef('fields')
const problem = useTemplateRef('problem')
const root = useTemplateRef('root')

const localeCodes = computed(() => schema.localeCodes.value)
const primaryLocale = computed(() => localeCodes.value[0] ?? 'en')
const recordLocales = computed(() =>
  current.value
    ? localesOf(current.value, localeCodes.value)
    : newRecordLocales(props.model, localeCodes.value),
)
const recordPrimary = computed(() => displayLocale(recordLocales.value, primaryLocale.value))
const showLocaleTabs = computed(
  () => props.model.fields.some((field) => field.localized) && localeCodes.value.length > 1,
)

// The groups' tabs stick below the languages, which stick too.
useStickyTabsOffset(root, () =>
  showLocaleTabs.value && state.value === 'ready'
    ? root.value?.querySelector('.record-drawer__locales')
    : null,
)

const localeOptions = computed(() =>
  (schema.schema.value?.locales ?? [])
    .filter((item) => recordLocales.value.includes(item.code))
    .map((item) => ({ value: item.code, label: item.name })),
)
const layout = computed(() => layoutOf(props.model))
const tabs = computed(() =>
  layout.value.filter(
    (item): item is Section & { id: string } =>
      isSection(item) && item.kind === 'tab' && item.id !== undefined,
  ),
)

const title = computed(() => {
  if (props.recordId === undefined) {
    return t('panel.relations.drawerTitle', { model: props.model.label })
  }

  const name = current.value
    ? recordTitle(current.value, props.model, primaryLocale.value) || t('panel.records.untitled')
    : undefined

  return name === undefined
    ? t('panel.relations.editRecordIn', { model: props.model.label })
    : t('panel.relations.editTitle', { name })
})
const fullPage = computed(() =>
  props.recordId === undefined
    ? ''
    : router.resolve({ name: 'record', params: { model: props.model.apiKey, id: props.recordId } })
        .href,
)

const values = ref<Record<string, unknown>>({})
const locale = ref('')
const activeTab = ref('')
const openGroups = ref(new Set<string>())
/** Values their editor cannot send yet, by error key. */
const unreadable = ref<Record<string, string>>({})
const busy = ref<'save' | 'publish' | null>(null)
/** The values as opened or last saved, to tell whether closing loses any. */
const savedValues = ref<Record<string, unknown>>({})
/** The values changed since, keyed as errors are. */
const changes = computed(() => changedKeys(props.model.fields, savedValues.value, values.value))
const dirty = computed(() => changes.value.length > 0)
/** What Publish offers: nothing, once the site shows the record as it is. */
const publishing = computed(() => publishAction(current.value?.status ?? null, dirty.value))

// Leaving the page underneath would lose them too, so it asks first.
useNestedUnsaved(() => open.value && dirty.value)
const confirmingDiscard = ref(false)
/** The drawer as Reka UI sees it: closing it with unsaved values asks first. */
const drawerOpen = computed({
  get: () => open.value,
  set: (next: boolean) => {
    if (next) open.value = true
    else close()
  },
})

function close(): void {
  if (busy.value !== null) return

  if (dirty.value) confirmingDiscard.value = true
  else open.value = false
}

function discard(): void {
  confirmingDiscard.value = false
  open.value = false
}

/** Fills the form from a record, or from the field defaults for a new one. */
function fill(record: EditorRecord | null): void {
  current.value = record
  unreadable.value = {}
  locale.value = recordPrimary.value
  // A locked field is not served and cannot be sent: it stays out of the form.
  values.value = Object.fromEntries(
    props.model.fields
      .filter((field) => !schema.isLocked(field))
      .map((field) => {
        if (record) {
          const value = record.draft[field.apiKey] ?? null

          return [
            field.apiKey,
            field.localized ? { ...(value as Record<string, unknown> | null) } : value,
          ]
        }

        return [
          field.apiKey,
          field.localized ? { [recordPrimary.value]: startingValue(field) } : startingValue(field),
        ]
      }),
  )
  savedValues.value = snapshot(values.value)
}

/**
 * Reads the linked record into the form, then focuses its first field; when
 * it cannot, shows why and focuses what can be done about it.
 */
async function load(id: string): Promise<void> {
  state.value = 'loading'
  clear()

  try {
    fill((await operation<{ record: EditorRecord }>('records.get', { id })).record)
    state.value = 'ready'
  } catch (error) {
    state.value = error instanceof ApiError && error.status === 404 ? 'missing' : 'failed'
  }

  await nextTick()

  if (state.value === 'ready') {
    if (fields.value) firstFocusable(fields.value, FIELDS)?.focus()
  } else if (problem.value) {
    firstFocusable(problem.value, 'button')?.focus()
  }
}

watch(
  open,
  (isOpen) => {
    if (!isOpen) return

    clear()
    hold.value = null
    conflict.value = null
    activeTab.value = tabs.value[0]?.id ?? ''
    openGroups.value = new Set(
      sectionsOf(layout.value)
        .filter((section) => section.kind === 'group' && section.collapsed !== true)
        .flatMap((section) => (section.id ? [section.id] : [])),
    )
    fill(null)

    if (props.recordId !== undefined) void load(props.recordId)
  },
  { immediate: true },
)

/** Reads the record again, dropping unsaved edits: what someone else saved, or the latest draft. */
function reload(): void {
  conflict.value = null

  if (current.value) void load(current.value.id)
}

/** Saves the form over what someone else saved since it was read. */
function overwrite(): void {
  const refused = conflict.value

  if (!refused || !current.value) return

  current.value = {
    ...current.value,
    meta: { ...current.value.meta, version: refused.found.version },
  }
  void save(refused.publish)
}

/** What the record session is given (`registries.recordSessions`), once the record is read; reading it again keeps the session. */
const sessionProps = computed<RecordSessionProps | null>(() =>
  current.value && (state.value === 'ready' || state.value === 'loading')
    ? {
        model: props.model,
        recordId: current.value.id,
        version: current.value.meta.version,
        dirty: dirty.value,
        hold: (next) => {
          hold.value = next
          // The notice of who holds the record says what a refusal for its lock said.
          if (next !== null && message.value === lockRefusal) message.value = ''
        },
        reload,
      }
    : null,
)

function setUnreadable(field: Field, code: string | null): void {
  const key = field.localized ? `${field.apiKey}.${locale.value}` : field.apiKey

  unreadable.value =
    code === null
      ? Object.fromEntries(
          Object.entries(unreadable.value).filter(
            ([item]) => item !== field.apiKey && !item.startsWith(`${field.apiKey}.`),
          ),
        )
      : { ...unreadable.value, [key]: code }
}

/** Shows the language and the tab of the first error. */
function showFirstError(): void {
  const keys = Object.keys(errors.value)
  const firstLocale = recordLocales.value.find((code) =>
    keys.some((key) => isKeyInLocale(key, code)),
  )

  if (firstLocale) locale.value = firstLocale

  const failing = sectionsHolding(layout.value, props.model.fields, keys)
  const firstTab = tabs.value.find((tab) => failing.has(tab.id))

  if (firstTab) activeTab.value = firstTab.id

  openGroups.value = new Set([...openGroups.value, ...failing])
}

/** A saved record; a save that asked to publish too says what publishing still needs. */
interface SaveResult {
  record: EditorRecord
  publishErrors?: Record<string, string>
}

async function save(publish: boolean): Promise<void> {
  // A linked record is only ever updated, once it has been read.
  if (locked.value || (props.recordId !== undefined && current.value === null)) return

  if (Object.keys(unreadable.value).length > 0) {
    report({ ...unreadable.value })
    showFirstError()

    return
  }

  busy.value = publish ? 'publish' : 'save'
  clear()
  conflict.value = null

  try {
    const sent = snapshot(values.value)
    // Saved and published in one step, for a model without drafts.
    const atOnce = publish && savesAndPublishes.value
    const input = { values: values.value, ...(atOnce ? { publish: true } : {}) }
    const saved = current.value
      ? await operation<SaveResult>('records.update', {
          id: current.value.id,
          version: current.value.meta.version,
          ...input,
        })
      : await operation<SaveResult>('records.create', { modelId: props.model.id, ...input })

    current.value = saved.record
    savedValues.value = sent
    void refreshPreview(props.model, saved.record.id)
    emit('saved', saved.record)

    if (saved.publishErrors) {
      report(saved.publishErrors)
      message.value = t('panel.records.publishRefused')
      showFirstError()

      return
    }

    if (publish && !atOnce) {
      current.value = (
        await operation<{ record: EditorRecord }>('records.publish', { id: saved.record.id })
      ).record
      emit('saved', current.value)
    }

    open.value = false
  } catch (error) {
    const found = recordConflict(error)
    const holder = recordHolder(error)

    if (found) {
      conflict.value = { found, publish }

      return
    }

    if (holder !== null) {
      lockRefusal = t('panel.records.locked', { name: holder })
      message.value = lockRefusal

      return
    }

    // A conversion may have started since the schema was read: reading it
    // again shows the notice and locks the form.
    if (error instanceof ApiError && WRITE_LOCKS.includes(error.reason ?? '')) await schema.load()

    capture(error)
    showFirstError()
  } finally {
    busy.value = null
  }
}
</script>

<template>
  <AppDialog v-model:open="drawerOpen" width="drawer" :title="title">
    <template v-if="(fullPage && state !== 'missing') || sessionProps" #actions>
      <component
        :is="recordSession()?.component"
        v-if="sessionProps && recordSession()"
        :key="sessionProps.recordId"
        v-bind="sessionProps"
      />
      <a
        v-if="fullPage && state !== 'missing'"
        class="record-drawer__full-page"
        :href="fullPage"
        target="_blank"
        rel="noopener"
      >
        <AppIcon :icon="ExternalLink" :size="14" />
        {{ t('panel.relations.fullPage') }}
        <span class="visually-hidden">{{ t('panel.common.newTab') }}</span>
      </a>
    </template>
    <form ref="root" class="record-drawer" novalidate @submit.prevent="save(savesAndPublishes)">
      <PanelTabs
        v-if="showLocaleTabs && state === 'ready'"
        v-model="locale"
        class="record-drawer__locales"
        id-prefix="drawer-locale"
        controls="record-drawer-fields"
        :label="t('panel.records.language')"
        :tabs="localeOptions"
      >
        <template #tab="{ tab }">
          {{ tab.label }}
          <template v-if="changes.some((key) => isKeyInLocale(key, tab.value))">
            <span class="record-drawer__changed" aria-hidden="true" />
            <span class="visually-hidden">{{ t('panel.common.hasChanges') }}</span>
          </template>
        </template>
      </PanelTabs>
      <AppNotice v-if="convertingField" tone="warning">
        {{
          convertingBlock
            ? t('panel.conversion.recordNoticeBlock', {
                name: convertingField.label,
                block: convertingBlock.label,
              })
            : t('panel.conversion.recordNotice', { name: convertingField.label })
        }}
      </AppNotice>
      <AppNotice v-else-if="migrating" tone="warning">
        {{ t('panel.conversion.migratingNotice') }}
      </AppNotice>
      <AppNotice v-if="hold" tone="warning">
        {{ hold.message }}
        <template v-if="hold.action" #actions>
          <AppButton variant="secondary" @click="hold.action.run()">
            {{ hold.action.label }}
          </AppButton>
        </template>
      </AppNotice>
      <RecordConflictNotice
        v-if="conflict"
        :conflict="conflict.found"
        :disabled="busy !== null"
        @reload="reload"
        @overwrite="overwrite"
      />
      <p v-if="message" class="record-drawer__error" role="alert">{{ message }}</p>
      <div
        v-if="state === 'missing' || state === 'failed'"
        ref="problem"
        class="record-drawer__problem"
        role="alert"
      >
        <p class="record-drawer__problem-text">
          {{
            state === 'missing'
              ? t('panel.relations.recordMissing')
              : t('panel.relations.recordLoadFailed')
          }}
        </p>
        <div class="record-drawer__problem-actions">
          <AppButton v-if="recordId && state === 'missing'" @click="emit('remove', recordId)">
            {{ t('panel.relations.removeMissing') }}
          </AppButton>
          <AppButton v-if="recordId" variant="secondary" @click="load(recordId)">
            {{ t('panel.relations.retry') }}
          </AppButton>
        </div>
      </div>
      <div
        v-else
        id="record-drawer-fields"
        ref="fields"
        class="record-drawer__fields"
        :role="showLocaleTabs ? 'tabpanel' : undefined"
        :aria-labelledby="showLocaleTabs ? `drawer-locale-${locale}` : undefined"
        :aria-busy="loading"
      >
        <template v-if="loading">
          <template v-if="showSkeleton">
            <AppSkeleton
              v-for="field in model.fields.slice(0, 4)"
              :key="field.id"
              height="var(--control-height)"
            />
          </template>
        </template>
        <RecordForm
          v-else
          v-model="values"
          v-model:active-tab="activeTab"
          v-model:open-groups="openGroups"
          id-prefix="drawer-value"
          :model="model"
          :locale="locale"
          :primary-locale="recordPrimary"
          :locales="recordLocales"
          :record-id="current?.id ?? null"
          :show-locale="localeCodes.length > 1"
          :show-codes="session.can('schema.manage')"
          :follows="current?.published == null"
          :errors="errors"
          :changes="changes"
          :field-error="fieldError"
          :editable="editable"
          @unreadable="setUnreadable"
        />
      </div>
      <footer class="record-drawer__actions">
        <StatusBadge
          v-if="current"
          class="record-drawer__status"
          :status="current.status"
          :unsaved="dirty"
          :publish-on-save="model.publishOnSave"
        />
        <AppButton variant="secondary" :disabled="busy !== null" @click="close">{{
          state === 'missing' || state === 'failed'
            ? t('panel.common.close')
            : t('panel.common.cancel')
        }}</AppButton>
        <AppButton
          v-if="savesAndPublishes && (state === 'loading' || state === 'ready')"
          type="submit"
          :busy="busy === 'publish'"
          :disabled="busy !== null || locked"
        >
          {{ t('panel.records.saveNow') }}
        </AppButton>
        <template v-else-if="state === 'loading' || state === 'ready'">
          <AppButton
            type="submit"
            variant="secondary"
            :class="{ 'record-drawer__save--unsaved': dirty }"
            :busy="busy === 'save'"
            :disabled="busy !== null || locked"
          >
            {{ t('panel.records.save') }}
          </AppButton>
          <AppButton
            v-if="canPublish"
            :busy="busy === 'publish'"
            :disabled="busy !== null || locked || publishing === 'published'"
            @click="save(true)"
          >
            <AppIcon :icon="Send" />
            {{
              recordId === undefined
                ? t('panel.records.saveAndPublish')
                : t(`panel.records.${publishing}`)
            }}
          </AppButton>
        </template>
      </footer>
    </form>
    <ConfirmDialog
      v-model:open="confirmingDiscard"
      :title="t('panel.relations.discardTitle')"
      :action="t('panel.relations.discard')"
      @confirm="discard"
    >
      <p>{{ t('panel.relations.discardText') }}</p>
      <p v-if="recordId === undefined && current">{{ t('panel.relations.discardLinked') }}</p>
    </ConfirmDialog>
  </AppDialog>
</template>

<style lang="scss" scoped>
@use '../../styles/tabs';

.record-drawer {
  display: flex;
  flex-direction: column;
  gap: var(--space-l);

  &__full-page {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    padding: var(--space-2xs) var(--space-xs);
    font-size: var(--text-s);
    color: var(--color-muted);
    text-decoration: none;
    white-space: nowrap;
    border-radius: var(--radius-s);

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }
  }

  &__locales {
    border-bottom: 1px solid var(--color-border);
  }

  &__changed {
    @include tabs.tab-changed;
  }

  // The status sits on the left of the actions.
  &__status {
    margin-right: auto;
  }

  // As in the record editor: Save draft asks for attention while unsaved.
  & &__save--unsaved {
    color: var(--color-accent-text);
    background: var(--color-accent-soft);
    border-color: var(--color-accent);
  }

  &__error {
    margin: 0;
    color: var(--color-danger);
  }

  &__problem {
    display: grid;
    gap: var(--space-s);
    justify-items: start;
    padding: var(--space-m);
    background: var(--color-danger-soft);
    border-radius: var(--radius-l);
  }

  &__problem-text {
    margin: 0;
  }

  &__problem-actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
  }

  // Takes the free height, so the actions sit at the bottom of the drawer.
  &__fields {
    display: grid;
    flex: 1;
    align-content: start;
    gap: var(--space-l);

    // A control reached by focus stays clear of the sticky languages, which
    // the dialog's own scroll padding adds the tabs to.
    @include tabs.where-sticky {
      :deep(*) {
        scroll-margin-top: var(--sticky-tabs-top, 0px);
      }
    }
  }

  // Stays in view at the bottom of the drawer while the form scrolls.
  &__actions {
    position: sticky;
    bottom: calc(var(--space-l) * -1);
    display: flex;
    gap: var(--space-xs);
    justify-content: flex-end;
    margin: 0 calc(var(--space-l) * -1) calc(var(--space-l) * -1);
    padding: var(--space-s) var(--space-l);
    background: var(--color-surface-raised);
    border-top: 1px solid var(--color-border);
  }
}
</style>
