<script setup lang="ts">
import { WRITE_LOCKS } from '../schema/conversion'
import {
  BadgeCheck,
  Check,
  Copy,
  DatabaseZap,
  Eye,
  EyeOff,
  FileX,
  History,
  KeyRound,
  Languages,
  Lock,
  PanelRight,
  Plus,
  Send,
  Trash2,
  X,
} from '@lucide/vue'
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { ApiError, operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import PanelTabs from '../../shared/components/PanelTabs.vue'
import StatusBadge from '../../shared/components/StatusBadge.vue'
import { shortcutAria, shortcutLabel, useShortcut } from '../../shared/shortcuts'
import { avatarColor, initials } from '../../shared/format'
import { useDelayedFlag } from '../../shared/useDelayedFlag'
import { useStickyTabsOffset } from '../../shared/useStickyTabsOffset'
import { useMediaQuery } from '../../shared/useMediaQuery'
import { useSession } from '../auth/session'
import AddLocaleDialog from '../components/AddLocaleDialog.vue'
import PageColumn from '../components/PageColumn.vue'
import RecordForm from '../components/RecordForm.vue'
import RecordConflictNotice from '../components/RecordConflictNotice.vue'
import RecordHistory from '../components/RecordHistory.vue'
import RecordSchedule from '../components/RecordSchedule.vue'
import ActionMenu, { type ActionMenuItem } from '../components/ActionMenu.vue'
import {
  addLocaleProblem,
  addableLocales,
  displayLocale,
  localesOf,
  newRecordLocales,
} from '../content/recordLocales'
import { withFieldValue } from '../content/recordContext'
import { refreshPreview } from '../content/recordPreviews'
import { publishAction } from '../content/publishAction'
import { recordTitle } from '../content/recordTitle'
import { recordConflict, recordHolder, type RecordConflict } from '../content/recordConflict'
import type { EditorRecord, RecordEditors, RecordLink } from '../content/types'
import { NO_SCHEDULE, type RecordSchedule as Schedule } from '../content/schedule'
import { missingLocales } from '../schema/modelOptions'
import { changedKeys, isKeyInLocale, snapshot } from '../content/unsavedChanges'
import { usePageCover } from '../pageCover'
import { providePageTitle } from '../pageTitle'
import { useDateFormat } from '../preferences/usePreferences'
import { usePreviews } from '../previews/usePreviews'
import { useKeepSamples } from '../samples/useKeepSamples'
import { MODEL_KIND_ICONS } from '../schema/modelKinds'
import { isSection, layoutOf, sectionsOf, sectionsHolding } from '../schema/layout'
import type { Field, Section } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useToastClearance, useToasts } from '../toasts'
import {
  recordSession,
  registries,
  type RecordActionProps,
  type RecordHold,
  type RecordSessionProps,
} from '../registries'
import { useFormErrors } from '../useFormErrors'
import { useLeaveGuard } from '../useLeaveGuard'
import { useStoredFlag } from '../useStoredFlag'
import { actorName } from '../users/users'
import { startingValue } from '../schema/fieldTypes'

/**
 * Creates or edits a record: a form generated from the model and laid out by
 * it (fields as wide as their presentation says, groups that open and close,
 * and tabs), with language tabs over the form when it has translated fields,
 * and a side panel with the actions, the record's status, who created and
 * last edited it and when, its ID to copy, and the records that link to it.
 * Delete and Unpublish ask first. People who may create records of the
 * model duplicate it from the toolbar's "⋯" menu: unsaved edits are saved
 * first, and the copy, a draft, opens. The tabs show
 * the record's languages (for a new record, those its model starts records
 * with); "+" adds another language, copying one or empty, and the toolbar's
 * "⋯" menu removes the language shown. Both change the record on the server, so
 * unsaved edits are saved first. Without language tabs, the record's title
 * takes the toolbar's row, so it starts where other screens' titles do.
 * The toolbar, the form, and the bottom bar share one column. With the panel closed, the
 * status follows the language tabs and Save draft and Publish sit in a bar
 * fixed to the bottom of the page. Below 1024 px the panel opens over the
 * page from the right, as a modal drawer, and the actions stay in the bar;
 * on a phone the status sits by the title instead. Saving changes the draft;
 * publishing makes it visible to sites. Saving with errors shows the first
 * language, tab, and group holding one. While a field of the model is being
 * converted, the form says so and nothing can be saved. The actions and
 * values the person's role does not allow are left out or shown read-only,
 * with a note saying why (a language tab with a lock is one they may only
 * read); the server enforces the same rules. While the form differs from
 * what was last loaded or saved, the status says "Unsaved changes", Save
 * draft takes the accent (Publish keeps its look, as the main action), the
 * language tabs, field tabs, and groups holding a change show a dot, and
 * leaving the page asks first. A model that publishes on save has one Save
 * button instead, which saves and publishes in one step; when a required
 * value is missing, the draft is kept and the form says what is missing.
 * People who may not publish save drafts there as anywhere else. A model
 * that saves incomplete drafts marks, once a draft is saved, what
 * publishing still needs, as errors are marked. A model that needs every
 * language says which public ones the record lacks, with a way to add
 * them: drafts save, but publishing is refused until it has them. Where
 * the structure may change, those who manage the schema mark a record as
 * initial data from the toolbar's "⋯" menu (or take the mark off), and
 * the panel's status says so quietly: its seeder file travels with the
 * schema files and creates it on other installations that lack it. People
 * who may edit keep a sample as real content from that menu, asked first. When
 * the site has a preview route and the saved record has a page (its model
 * has a slug field, or is a single record), Open preview saves unsaved
 * edits as a draft and opens the site on the language shown, in a new tab.
 * The side panel also shows the record's schedule, which people who may
 * publish plan, change, and cancel, and opens its history, where a
 * revision is compared with the draft and restored by people who may edit.
 */
const { t, te } = useI18n()
const dates = useDateFormat()
const route = useRoute()
const router = useRouter()
const session = useSession()
const schema = useSchema()
const toasts = useToasts()
const previews = usePreviews()
const { message, errors, capture, clear, report, fieldError } = useFormErrors(
  (key) => model.value?.fields.some((field) => field.apiKey === key.split('.')[0]) === true,
)

type Action = 'save' | 'publish' | 'unpublish' | 'delete' | 'duplicate' | 'locales' | 'preview'

const model = computed(() => schema.modelByApiKey(String(route.params.model)))
/** The field being converted, which keeps the model's records from being written. */
const convertingField = computed(() =>
  model.value ? schema.convertingField(model.value) : undefined,
)
/** The block model that field belongs to, when the records hold its blocks. */
const convertingBlock = computed(() =>
  model.value ? schema.convertingBlock(model.value) : undefined,
)
const migrating = computed(() => (model.value ? schema.isMigrating(model.value) : false))
const recordId = computed(() => (typeof route.params.id === 'string' ? route.params.id : null))
const locales = computed(() => schema.schema.value?.locales ?? [])
const localeCodes = computed(() => schema.localeCodes.value)
const primaryLocale = computed(() => localeCodes.value[0] ?? 'en')
const translated = computed(() => model.value?.fields.some((field) => field.localized) === true)
const layout = computed(() => (model.value ? layoutOf(model.value) : []))
const tabs = computed(() =>
  layout.value.filter(
    (item): item is Section & { id: string } =>
      isSection(item) && item.kind === 'tab' && item.id !== undefined,
  ),
)
const invalidSections = computed(() =>
  sectionsHolding(layout.value, model.value?.fields ?? [], Object.keys(errors.value)),
)
const activeTab = ref('')
/** Groups shown open; each starts as the model says. */
const openGroups = ref(new Set<string>())

const record = ref<EditorRecord | null>(null)
/** Who created and last edited the record, as the server last said. */
const editors = ref<RecordEditors>({ createdBy: null, updatedBy: null })
/**
 * Whether the record is marked as initial data (a production seeder), as
 * `records.get` tells those who manage the schema; null for anyone else.
 */
const initialData = ref<boolean | null>(null)
/** Marking needs open schema editing and nothing pending, as schema edits do. */
const canMarkInitialData = computed(() => initialData.value !== null && schema.editable.value)
type MenuAction = 'duplicate' | 'initialData' | 'keepSample' | 'removeLocale'

/** The toolbar's "⋯" menu: what the person may do with the record beyond its form. */
const menuItems = computed<ActionMenuItem<MenuAction>[]>(() => [
  ...(can.value.duplicate
    ? [{ key: 'duplicate' as const, label: t('panel.records.duplicate'), icon: Copy }]
    : []),
  ...(canMarkInitialData.value
    ? [
        {
          key: 'initialData' as const,
          label: t(
            initialData.value
              ? 'panel.records.initialData.unmark'
              : 'panel.records.initialData.mark',
          ),
          icon: DatabaseZap,
        },
      ]
    : []),
  ...(record.value?.sample === true && can.value.save
    ? [{ key: 'keepSample' as const, label: t('panel.samples.keep.action'), icon: BadgeCheck }]
    : []),
  ...(canRemoveLocale.value
    ? [
        {
          key: 'removeLocale' as const,
          label: t('panel.records.removeLocale.action', { name: localeName(locale.value) }),
          icon: Trash2,
          danger: true,
        },
      ]
    : []),
])
const markingInitialData = ref(false)
/** The records that link to this one, and how many there are; null until read. */
const links = ref<{ links: RecordLink[]; total: number } | null>(null)
/** The publication and unpublication planned for the record, as the server last said. */
const schedule = ref<Schedule>(NO_SCHEDULE)
const historyOpen = ref(false)
const linksFailed = ref(false)
const copied = ref(false)
const values = ref<Record<string, unknown>>({})
/** The values as last loaded or saved, to tell whether the form has unsaved edits. */
const savedValues = ref<Record<string, unknown>>({})
/** The values changed since, keyed as errors are. */
const changes = computed(() =>
  changedKeys(model.value?.fields ?? [], savedValues.value, values.value),
)
const dirty = computed(() => changes.value.length > 0)
/** Whether saving has anything to send: a new record always does. */
const unsaved = computed(() => record.value === null || dirty.value)
/** What Publish offers: nothing, once the site shows the record as it is. */
const publishing = computed(() => publishAction(record.value?.status ?? null, dirty.value))
/** The record's languages, or those a new record of the model starts with. */
const recordLocales = computed(() => {
  if (record.value) return localesOf(record.value, localeCodes.value)

  return model.value ? newRecordLocales(model.value, localeCodes.value) : localeCodes.value
})
/** The language the record is named in, and shared slugs are made from. */
const recordPrimary = computed(() => displayLocale(recordLocales.value, primaryLocale.value))
/** Values their editor cannot send yet (invalid JSON, half a location), by error key. */
const unreadable = ref<Record<string, string>>({})
const locale = ref('')
const busy = ref<Action | null>(null)
/** What keeps the form read only while someone else edits the record (`RecordSession`). */
const hold = ref<RecordHold | null>(null)
/** The error a write refused for someone else's lock showed, which the hold's notice replaces. */
let lockRefusal = ''
/** A change refused because someone saved the record after the form read it. */
const conflict = ref<RecordConflict | null>(null)
// Saving and publishing send the form's values, so leaving asks nothing
// meanwhile; other actions leave them unsent.
const {
  asking: confirmingLeave,
  leave,
  pass,
} = useLeaveGuard(() => dirty.value && busy.value !== 'save' && busy.value !== 'publish')
const confirmingDelete = ref(false)
const confirmingUnpublish = ref(false)
const confirmingKeep = ref(false)
const keepSamples = useKeepSamples()
/** The form appears once the record is here, so nothing typed is overwritten. */
const loading = ref(false)
/** Why the record asked for is not in the form: deleted since (`missing`), or not read. */
const loadProblem = ref<'missing' | 'failed' | null>(null)
/**
 * Nothing is saved while the record loads, was not read, or its model is
 * being converted, nor while another action is still on its way: a second
 * click would otherwise create a new record twice.
 */
const locked = computed(
  () =>
    loading.value ||
    loadProblem.value !== null ||
    convertingField.value !== undefined ||
    migrating.value ||
    busy.value !== null,
)
const showSkeleton = useDelayedFlag(loading)
const form = useTemplateRef('form')
const bar = useTemplateRef('bar')
const sidePanel = useTemplateRef('sidePanel')
const main = useTemplateRef('main')
const toolbar = useTemplateRef('toolbar')
const danger = useTemplateRef('danger')

// Toasts stay clear of the bottom bar, the side panel, and Unpublish and Delete.
useToastClearance({ bar, side: sidePanel, actions: danger })

// The groups' tabs stick below the toolbar, which sticks too.
useStickyTabsOffset(main, () => toolbar.value)

/** The side panel on wide screens, collapsed by choice and remembered by this browser. */
const panelCollapsed = useStoredFlag('croon.recordPanelCollapsed', false)
/**
 * Below 64rem the panel is hidden and opens over the page from the right,
 * as the menu does from the left: a modal drawer until it closes.
 */
const narrow = useMediaQuery('(width < 64rem)')
/** On a phone the bottom bar has room for its actions alone, so the status sits by the title. */
const phone = useMediaQuery('(width < 40rem)')
const drawerOpen = ref(false)
const drawer = computed(() => narrow.value && drawerOpen.value)
const panelShown = computed(() => (narrow.value ? drawerOpen.value : !panelCollapsed.value))
/** Where Save draft and Publish are: the side panel, else the bottom bar. */
const actionsPlace = computed(() => {
  // A record that was not read has nothing to save or publish.
  if (loadProblem.value !== null) return 'none'

  return narrow.value || panelCollapsed.value ? 'bar' : 'panel'
})
/** A record that was not read has no details to show either. */
const panelHidden = computed(() => !panelShown.value || loadProblem.value !== null)
const panelLabel = computed(() =>
  t(panelShown.value ? 'panel.records.hidePanel' : 'panel.records.showPanel'),
)
const panelToggle = useTemplateRef('panelToggle')

/** Shows or hides the panel; the drawer takes focus when it opens. */
async function togglePanel(): Promise<void> {
  if (!narrow.value) {
    panelCollapsed.value = !panelCollapsed.value

    return
  }

  if (drawerOpen.value) {
    await closeDrawer()

    return
  }

  drawerOpen.value = true
  await nextTick()
  sidePanel.value?.focus()
}

/** Closes the drawer and, once the page is no longer inert, returns focus to its toggle. */
async function closeDrawer(): Promise<void> {
  if (!drawerOpen.value) return

  drawerOpen.value = false
  await nextTick()
  panelToggle.value?.$el.focus()
}

// The page behind the drawer, top bar included, is inert while it is open.
usePageCover(() => drawer.value)

// A change of page or a wider screen closes the drawer; focus inside it
// returns to its toggle.
watch([narrow, () => route.fullPath], async () => {
  const focusWasInside = sidePanel.value?.contains(document.activeElement) === true

  drawerOpen.value = false

  if (!focusWasInside) return

  await nextTick()
  panelToggle.value?.$el.focus()
})

/** Only the latest load may fill the form: earlier replies arrive too late. */
let latestLoad = 0
/**
 * Counts the records the form has shown, a new one saved in place not
 * counting: an answer to a request sent for an earlier one is not the form's.
 */
let openForm = 0

/** What `save()` throws when another record opened while it ran: its answer is not the form's. */
class RecordLeft extends Error {}

const heading = computed(() => {
  const current = model.value

  if (!current || loading.value) return ''
  if (loadProblem.value !== null) return current.label
  if (!record.value) return t('panel.records.newHeading', { model: current.label })

  return recordTitle(record.value, current, primaryLocale.value) || t('panel.records.untitled')
})

providePageTitle(() => heading.value)

/** The record's languages, as the project names them. */
const sources = computed(() =>
  locales.value.filter((item) => recordLocales.value.includes(item.code)),
)
const localeOptions = computed(() =>
  sources.value.map((item) => ({
    value: item.code,
    label: item.name,
    // Only a hidden language's tab needs a tooltip, to say what its dot means.
    title:
      item.status === 'hidden'
        ? `${item.name} · ${t('panel.languages.statuses.hidden')}`
        : undefined,
    hidden: item.status === 'hidden',
  })),
)
const showLocaleTabs = computed(
  () => translated.value && localeCodes.value.length > 1 && loadProblem.value === null,
)
/** Public languages a record of a model that needs every language still lacks. */
const missing = computed(() =>
  model.value
    ? missingLocales(
        model.value,
        recordLocales.value,
        locales.value.filter((item) => item.status === 'public').map((item) => item.code),
      )
    : [],
)
const missingNames = computed(() => missing.value.map(localeName).join(', '))

void previews.load()

/** Whether the saved record has a page on the site to preview, and the site has a route for it. */
const canPreview = computed(
  () =>
    previews.entryUrl.value !== null &&
    record.value !== null &&
    (model.value?.kind === 'singleton' ||
      model.value?.fields.some((field) => field.type === 'slug') === true),
)

/**
 * What the person's role lets them do with this model's records: save
 * (create a new record, or edit this one), publish and unpublish, delete,
 * and change the record's languages. While the record session holds the
 * record for someone else, the form is read only and none of them is
 * offered. The server checks each action again.
 */
const can = computed(() => {
  const id = model.value?.id ?? ''
  const free = hold.value === null

  return {
    save: free && session.canContent(id, record.value ? 'edit' : 'create'),
    publish: free && session.canContent(id, 'publish'),
    // One Save that publishes too, for a model without drafts.
    saveAndPublish:
      free &&
      model.value?.publishOnSave === true &&
      session.canContent(id, record.value ? 'edit' : 'create') &&
      session.canContent(id, 'publish'),
    delete: free && session.canContent(id, 'delete'),
    // A copy is another record of the model, which a single record never has.
    duplicate:
      record.value !== null &&
      model.value?.kind !== 'singleton' &&
      session.canContent(id, 'create'),
    // A new record is created before a language is added to it.
    languages:
      free &&
      session.canContent(id, 'edit') &&
      (record.value !== null || session.canContent(id, 'create')),
  }
})

/** Whether the person may change `field` in the language shown: shared values need every language. */
function editable(field: Field): boolean {
  return can.value.save && session.canEditLocale(field.localized ? locale.value : null)
}

/**
 * What the actions packages add to the header are given
 * (`registries.recordActions`): the record, the language shown, and a way
 * to set any field's value as an unsaved change.
 */
const recordActionProps = computed<RecordActionProps | null>(() =>
  model.value
    ? {
        model: model.value,
        recordId: record.value?.id ?? null,
        locale: locale.value,
        locales: recordLocales.value,
        values: values.value,
        editable,
        disabled: locked.value,
        setValue: (field, code, value) => {
          values.value = withFieldValue(values.value, field, code, value)
        },
      }
    : null,
)

/** Why some values cannot change here, if any: the model, the language shown, or shared values. */
const readOnlyNote = computed(() => {
  if (hold.value !== null) return ''

  if (!model.value || !can.value.save) return t('panel.records.readOnly.model')

  if (showLocaleTabs.value && !session.canEditLocale(locale.value)) {
    return t('panel.records.readOnly.locale', { name: localeName(locale.value) })
  }

  return model.value.fields.some((field) => !field.localized) && !session.canEditLocale(null)
    ? t('panel.records.readOnly.shared')
    : ''
})

/** The project's languages the record can add: those the person may edit. */
const addable = computed(() => {
  const codes = addableLocales(recordLocales.value, localeCodes.value)

  return locales.value.filter(
    (item) => codes.includes(item.code) && session.canEditLocale(item.code),
  )
})
const addingLocale = ref(false)
/** Why adding a language was refused, shown in its dialog. */
const addError = ref('')
/** The language whose removal is being confirmed. */
const removingLocale = ref<string | null>(null)
/** Whether the language shown may be removed: a record always keeps one. */
const canRemoveLocale = computed(
  () =>
    showLocaleTabs.value &&
    can.value.languages &&
    recordLocales.value.length > 1 &&
    session.canEditLocale(locale.value) &&
    !loading.value &&
    loadProblem.value === null &&
    convertingField.value === undefined &&
    !migrating.value,
)
const confirmingRemoval = computed({
  get: () => removingLocale.value !== null,
  set: (open) => {
    if (!open) removingLocale.value = null
  },
})

/**
 * Fills the form from a record, or from the field defaults for a new one.
 */
function reset(next: EditorRecord | null): void {
  record.value = next
  copied.value = false
  unreadable.value = {}
  // A locked field is not served and cannot be sent: it stays out of the form.
  values.value = Object.fromEntries(
    (model.value?.fields ?? [])
      .filter((field) => !schema.isLocked(field))
      .map((field) => {
        if (next) {
          const value = next.draft[field.apiKey] ?? null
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
 * What the person last asked of this record (save, publish, delete, a
 * language change, a preview, or a copy), so Overwrite repeats that, and
 * only that, over what someone else saved.
 */
let lastAttempt: (() => Promise<unknown>) | null = null

watch(
  [model, recordId],
  async ([currentModel, id], previous) => {
    const load = ++latestLoad
    // A new record saved for the first time stays the same form: its
    // language, tab, and open groups are kept.
    const sameRecord =
      previous !== undefined &&
      previous[0]?.id === currentModel?.id &&
      (previous[1] === id || (previous[1] === null && record.value?.id === id))

    clear()
    confirmingDelete.value = false
    confirmingUnpublish.value = false
    confirmingKeep.value = false
    loading.value = false
    loadProblem.value = null
    conflict.value = null
    lastAttempt = null

    if (!sameRecord) {
      openForm++
      // The record session keeps the same record's hold; another record starts without one.
      hold.value = null
      locale.value = primaryLocale.value
      activeTab.value = tabs.value[0]?.id ?? ''
      openGroups.value = new Set(
        sectionsOf(layout.value)
          .filter((section) => section.kind === 'group' && section.collapsed !== true)
          .flatMap((section) => (section.id ? [section.id] : [])),
      )
    }

    if (!currentModel) return

    if (id === null) {
      reset(null)
      editors.value = { createdBy: null, updatedBy: null }
      links.value = null
      schedule.value = NO_SCHEDULE

      return
    }

    // A record saved here for the first time is already in the form.
    if (record.value?.id === id) return

    await read(id, load)
  },
  { immediate: true },
)

/**
 * Reads the record into the form. One that cannot be read leaves no form:
 * an empty one would save as a new record from this record's address.
 */
async function read(id: string, load: number): Promise<void> {
  loading.value = true
  loadProblem.value = null

  try {
    const result = await operation<RecordResult>('records.get', { id })

    if (load === latestLoad) {
      reset(result.record)
      editors.value = result.editors
      initialData.value = result.initialData ?? null
      schedule.value = result.schedule ?? NO_SCHEDULE
      void loadLinks(id, load)
    }
  } catch (error) {
    if (load === latestLoad) {
      reset(null)
      loadProblem.value = error instanceof ApiError && error.status === 404 ? 'missing' : 'failed'
    }
  } finally {
    if (load === latestLoad) loading.value = false
  }
}

watch(addingLocale, (open) => {
  if (open) addError.value = ''
})

// The language shown is always one of the record's.
watch(recordLocales, (codes) => {
  if (!codes.includes(locale.value)) locale.value = displayLocale(codes, primaryLocale.value)
})

function localeName(code: string): string {
  return locales.value.find((item) => item.code === code)?.name ?? code
}

/**
 * Notes, or forgets, a value of `field` its editor cannot send yet, in the
 * language shown. An editor that becomes readable again (for instance on a
 * change of language, which reloads it) forgets every language of the field.
 */
function setUnreadable(field: Field, code: string | null): void {
  const key = field.localized ? `${field.apiKey}.${locale.value}` : field.apiKey

  if (code !== null) {
    unreadable.value = { ...unreadable.value, [key]: code }

    return
  }

  unreadable.value = Object.fromEntries(
    Object.entries(unreadable.value).filter(
      ([item]) => item !== field.apiKey && !item.startsWith(`${field.apiKey}.`),
    ),
  )
}

function localeHasErrors(code: string): boolean {
  return Object.keys(errors.value).some((key) => isKeyInLocale(key, code))
}

function localeHasChanges(code: string): boolean {
  return changes.value.some((key) => isKeyInLocale(key, code))
}

/**
 * A record and who created and last edited it, as operations on one record
 * answer; a save that asked to publish too says what publishing still needs.
 */
interface RecordResult {
  record: EditorRecord
  editors: RecordEditors
  /** Whether it is marked as initial data; only for those who manage the schema. */
  initialData?: boolean
  /** What is planned for it; only `records.get` answers it. */
  schedule?: Schedule
  publishErrors?: Record<string, string>
  /** What publishing still needs, after saving a draft of a model that saves incomplete drafts. */
  incomplete?: Record<string, string>
}

/**
 * Marks the record as initial data, or takes the mark off: its seeder file
 * is written to the schema folder, or removed.
 */
async function toggleInitialData(): Promise<void> {
  if (!record.value || markingInitialData.value) return

  const marking = initialData.value !== true
  markingInitialData.value = true

  try {
    const result = await operation<{ initialData: boolean }>(
      marking ? 'seeders.mark' : 'seeders.unmark',
      { recordId: record.value.id },
    )
    initialData.value = result.initialData
    toasts.show(
      t(marking ? 'panel.records.initialData.marked' : 'panel.records.initialData.unmarked'),
    )
  } catch (error) {
    toasts.show(
      error instanceof ApiError && error.reason !== null && te(`panel.reasons.${error.reason}`)
        ? t(`panel.reasons.${error.reason}`)
        : t('panel.errors.unexpected'),
      'error',
    )
  } finally {
    markingInitialData.value = false
  }
}

/** Reads the record again: one that could not be read, or one changed elsewhere, dropping unsaved edits. */
function retry(): void {
  conflict.value = null
  clear()

  if (recordId.value !== null) void read(recordId.value, ++latestLoad)
}

/** Repeats what was refused over what someone else saved since the record was read. */
function overwrite(): void {
  const found = conflict.value

  if (!found || !record.value) return

  record.value = { ...record.value, meta: { ...record.value.meta, version: found.version } }
  conflict.value = null
  void (lastAttempt ?? (() => run('save')))()
}

/**
 * What the record session is given (`registries.recordSessions`), once
 * the record is saved and read; reading it again keeps the session.
 */
const sessionProps = computed<RecordSessionProps | null>(() =>
  model.value && record.value && loadProblem.value === null
    ? {
        model: model.value,
        recordId: record.value.id,
        version: record.value.meta.version,
        dirty: dirty.value,
        hold: (next) => {
          hold.value = next
          // The notice of who holds the record says what a refusal for its lock said.
          if (next !== null && message.value === lockRefusal) message.value = ''
        },
        reload: retry,
      }
    : null,
)

/** Reads the records that link to this one; only the latest load may show them. */
async function loadLinks(id: string, load: number): Promise<void> {
  links.value = null
  linksFailed.value = false

  try {
    const result = await operation<{ links: RecordLink[]; total: number }>('records.links', { id })

    if (load === latestLoad) links.value = result
  } catch {
    if (load === latestLoad) linksFailed.value = true
  }
}

/**
 * Whether `answered` is the record the form shows now, by the address: a
 * new record of its model while it has none yet. An answer that arrives
 * after another record opened belongs to the record that sent it.
 */
function isOpen(answered: EditorRecord): boolean {
  return recordId.value === null
    ? record.value === null && model.value?.apiKey === answered.model
    : recordId.value === answered.id
}

/**
 * Whether the form the action began in (`opened`, its `openForm`) still shows the
 * record `id`: an answer that arrives after the person left takes them nowhere.
 */
function isStillHere(opened: number, id: string): boolean {
  return opened === openForm && recordId.value === id
}

/**
 * Takes a record an operation answered with, and who edited it, unless
 * another record opened meanwhile; answers the record taken.
 */
function accept(result: RecordResult): EditorRecord | null {
  if (!isOpen(result.record)) return null

  record.value = result.record
  editors.value = result.editors

  if (model.value) void refreshPreview(model.value, result.record.id)

  return result.record
}

/** Fills the form with a revision restored as the draft. */
function restored(result: RecordResult): void {
  const current = accept(result)

  if (!current) return

  reset(current)
  clear()
}

/** Copies the record's ID; "Copied" is announced and stays until the record changes. */
async function copyId(): Promise<void> {
  if (!record.value) return

  try {
    await navigator.clipboard.writeText(record.value.id)
    copied.value = true
  } catch {
    toasts.show(t('panel.records.info.copyFailed'), 'error')
  }
}

/** A person's name, or that an API token or a deleted person edited it (`actorName`). */
function editorName(editor: RecordEditors['createdBy']): string {
  if (!editor) return '—'

  return actorName(editor, t)
}

function linkTitle(link: RecordLink): string {
  return link.title || t('panel.records.untitled')
}

/** What the confirmation of a deletion says about records that link here. */
const deleteLinks = computed(() => links.value?.total ?? 0)

/**
 * Saves the form, and publishes it in the same step with `publish`; the
 * answer says what publishing still needs, if anything. Throws
 * `RecordLeft` when another record opened before it answered.
 */
async function save(publish = false): Promise<RecordResult | null> {
  const current = model.value

  if (!current) return null

  const opened = openForm
  const sent = snapshot(values.value)
  // Nothing can link to a record before it exists.
  const created = record.value === null
  const result = record.value
    ? await operation<RecordResult>('records.update', {
        id: record.value.id,
        version: record.value.meta.version,
        values: values.value,
        ...(publish ? { publish } : {}),
      })
    : await operation<RecordResult>('records.create', {
        modelId: current.id,
        values: values.value,
        ...(publish ? { publish } : {}),
      })

  // Another record opened meanwhile: the form shows its values now, and
  // whatever was to follow this save is left undone.
  if (opened !== openForm) throw new RecordLeft()

  accept(result)
  savedValues.value = sent

  if (created) {
    links.value = { links: [], total: 0 }
    linksFailed.value = false
  }

  // A new record moves to its own address, unless the person left meanwhile.
  if (route.name === 'record-new' && route.params.model === current.apiKey) {
    await pass(() =>
      router.replace({
        name: 'record',
        params: { model: current.apiKey, id: result.record.id },
      }),
    )
  }

  return result
}

async function run(action: Action): Promise<void> {
  // One action at a time, however it is asked for: a button, Enter, a shortcut.
  if (busy.value !== null) return

  // Values the editor cannot read yet are fixed before anything is saved.
  if ((action === 'save' || action === 'publish') && Object.keys(unreadable.value).length > 0) {
    report({ ...unreadable.value })
    await focusFirstError()

    return
  }

  const opened = openForm
  busy.value = action
  clear()
  conflict.value = null
  lastAttempt = () => run(action)

  try {
    if (action === 'save' && can.value.saveAndPublish) {
      const result = await save(true)

      if (result?.publishErrors) {
        await showPublishRefused(result.publishErrors)
      } else {
        toasts.show(t('panel.toasts.recordSaved'))
      }
    } else if (action === 'save') {
      const result = await save()

      toasts.show(t('panel.toasts.draftSaved'))

      if (result?.incomplete) {
        report(result.incomplete)
        message.value = missingIn(result.incomplete)
          ? t('panel.records.missingLocalesSaved', { names: missingNames.value })
          : t('panel.records.incompleteSaved')
      }
    } else if (action === 'publish') {
      // Values left as they were need no saving, which a role may not be allowed.
      const current = unsaved.value ? (await save())?.record : record.value

      if (current) {
        accept(await operation<RecordResult>('records.publish', { id: current.id }))
        toasts.show(t('panel.toasts.recordPublished'))
      }
    } else if (action === 'unpublish' && record.value) {
      accept(await operation<RecordResult>('records.unpublish', { id: record.value.id }))
      toasts.show(t('panel.toasts.recordUnpublished'))
    } else if (action === 'delete' && record.value && model.value) {
      const { id, meta } = record.value
      const { apiKey } = model.value

      await operation('records.delete', { id, version: meta.version })
      toasts.show(t('panel.toasts.recordDeleted'))
      // Its unsaved values went with it: leaving asks nothing.
      if (isStillHere(opened, id)) {
        await pass(() => router.replace({ name: 'records', params: { model: apiKey } }))
      }
    }
  } catch (error) {
    await fail(error, opened)
  } finally {
    busy.value = null
    confirmingDelete.value = false
    confirmingUnpublish.value = false
  }
}

/** Why a preview could not open, in words: the server's reason, or a general one. */
function previewError(error: unknown): string {
  if (error instanceof ApiError) {
    if (error.errors.locale) return t('panel.records.previewNoLocale')
    if (error.reason && te(`panel.reasons.${error.reason}`))
      return t(`panel.reasons.${error.reason}`)
  }

  return t('panel.errors.unexpected')
}

/**
 * Opens the record's page on the site, in the language shown, with its
 * unsaved edits kept as a draft first. The tab opens at once, while the
 * click still counts, and goes to the address when the server has made it.
 */
async function openPreview(): Promise<void> {
  const current = record.value

  if (!current || busy.value !== null) return

  lastAttempt = openPreview

  // Values the editor cannot read yet are fixed before anything is saved.
  if (dirty.value && Object.keys(unreadable.value).length > 0) {
    report({ ...unreadable.value })
    await focusFirstError()

    return
  }

  const tab = window.open('', '_blank')

  if (!tab) {
    toasts.show(t('panel.errors.unexpected'), 'error')

    return
  }

  tab.opener = null
  const opened = openForm
  busy.value = 'preview'
  clear()

  try {
    if (dirty.value && can.value.save) {
      try {
        await save()
      } catch (error) {
        tab.close()
        await fail(error, opened)

        return
      }
    }

    const link = await operation<{ url: string }>('previews.link', {
      id: current.id,
      locale: locale.value,
    })

    tab.location.href = link.url
  } catch (error) {
    tab.close()
    toasts.show(previewError(error), 'error')
  } finally {
    busy.value = null
  }
}

/**
 * Adds a language to the record, or removes one, after saving unsaved
 * edits: the record changes on the server, and the form shows it after.
 */
async function changeLocales(
  name: 'records.addLocale' | 'records.removeLocale',
  input: Record<string, string>,
  done: string,
  explain?: (error: unknown) => Promise<boolean>,
): Promise<boolean> {
  if (busy.value !== null) return false

  // Values the editor cannot read yet are fixed before anything is saved.
  if (Object.keys(unreadable.value).length > 0) {
    closeLocaleDialogs()
    report({ ...unreadable.value })
    await focusFirstError()

    return false
  }

  const opened = openForm
  busy.value = 'locales'
  clear()
  lastAttempt = () => changeLocales(name, input, done, explain)

  try {
    const saved = unsaved.value ? await save(can.value.saveAndPublish) : null
    const current = saved ? saved.record : record.value

    if (!current) return false

    let result: RecordResult

    try {
      result = await operation<RecordResult>(name, {
        id: current.id,
        version: current.meta.version,
        ...input,
      })
    } catch (error) {
      // A refusal its dialog explains keeps the dialog open.
      if (explain && (await explain(error))) return false

      throw error
    }

    // Another record opened meanwhile: the form is its.
    if (opened !== openForm) return false

    reset(result.record)
    editors.value = result.editors
    closeLocaleDialogs()
    toasts.show(done)

    // Saved first, but not published: the form says what is missing.
    if (saved?.publishErrors) await showPublishRefused(saved.publishErrors)

    return true
  } catch (error) {
    closeLocaleDialogs()
    await fail(error, opened)

    return false
  } finally {
    busy.value = null
  }
}

/**
 * Duplicates the record and opens the copy, a draft, after saving unsaved
 * edits so the copy holds what the form shows.
 */
async function duplicate(): Promise<void> {
  const current = model.value

  if (!record.value || !current || busy.value !== null) return

  lastAttempt = duplicate

  // Values the editor cannot read yet are fixed before anything is saved.
  if (dirty.value && Object.keys(unreadable.value).length > 0) {
    report({ ...unreadable.value })
    await focusFirstError()

    return
  }

  const opened = openForm
  busy.value = 'duplicate'
  clear()

  try {
    const saved = dirty.value ? await save(can.value.saveAndPublish) : null

    // Saved first, but not published: the form says what is missing.
    if (saved?.publishErrors) {
      await showPublishRefused(saved.publishErrors)

      return
    }

    const { id } = record.value
    const copy = await operation<RecordResult>('records.duplicate', { id })

    // "This is the copy" is only true where it opens.
    if (!isStillHere(opened, id)) {
      toasts.show(t('panel.toasts.recordDuplicatedElsewhere'))

      return
    }

    toasts.show(t('panel.toasts.recordDuplicated'))
    await pass(() =>
      router.push({ name: 'record', params: { model: current.apiKey, id: copy.record.id } }),
    )
  } catch (error) {
    await fail(error, opened)
  } finally {
    busy.value = null
  }
}

function selectMenuItem(key: MenuAction): void {
  if (key === 'keepSample') confirmingKeep.value = true
  else if (key === 'removeLocale') removingLocale.value = locale.value
  else void (key === 'duplicate' ? duplicate() : toggleInitialData())
}

/** Keeps the sample as real content; the form, with its unsaved edits, stays as it is. */
async function keepSample(): Promise<void> {
  const id = record.value?.id

  if (id === undefined) return

  const kept = await keepSamples.keep([id])
  confirmingKeep.value = false

  if (record.value?.id === id && kept.includes(id)) {
    record.value = { ...record.value, sample: false }
  }
}

/** Whether errors name public languages the record lacks (`locales.en`), which the notice lists. */
function missingIn(found: Readonly<Record<string, string>>): boolean {
  return missing.value.length > 0 && Object.keys(found).some((key) => key.startsWith('locales.'))
}

function closeLocaleDialogs(): void {
  addingLocale.value = false
  removingLocale.value = null
}

async function addLocale(code: string, copyFrom: string | null): Promise<void> {
  addError.value = ''
  const added = await changeLocales(
    'records.addLocale',
    copyFrom === null ? { locale: code } : { locale: code, copyFrom },
    t('panel.toasts.localeAdded', { name: localeName(code) }),
    explainAddRefusal,
  )

  if (added) locale.value = code
}

/**
 * Explains in the Add a language dialog why adding was refused, and says
 * whether it did; other errors go to the form. When the record or the
 * project's languages changed elsewhere, both are read again first.
 */
async function explainAddRefusal(error: unknown): Promise<boolean> {
  const problem =
    error instanceof ApiError
      ? addLocaleProblem(error.errors, model.value?.fields ?? [])
      : undefined

  if (!problem) return false

  if (problem.kind === 'notUnique') {
    addError.value = t('panel.records.addLocale.notUnique', {
      field: problem.field.label,
      language: localeName(problem.locale),
    })

    return true
  }

  await schema.load()

  if (record.value) {
    const result = await operation<RecordResult>('records.get', { id: record.value.id })

    reset(result.record)
    editors.value = result.editors
  }

  addError.value = t(`panel.records.addLocale.${problem.kind}`)

  return true
}

async function removeLocale(): Promise<void> {
  const code = removingLocale.value

  if (code === null) return

  await changeLocales(
    'records.removeLocale',
    { locale: code },
    t('panel.toasts.localeRemoved', { name: localeName(code) }),
  )
}

/** Says that a save was kept but not published, and shows what publishing still needs. */
async function showPublishRefused(publishErrors: Record<string, string>): Promise<void> {
  report(publishErrors)
  message.value = missingIn(publishErrors)
    ? t('panel.records.missingLocales', { names: missingNames.value })
    : t('panel.records.publishRefused')
  await focusFirstError()
}

/**
 * Shows why an action failed, on the form of the record it was for
 * (`opened`, as `openForm` counted then). Once another record is open, it
 * says only that the action on the record left failed, and nothing when
 * that record's save just answered too late.
 */
async function fail(error: unknown, opened: number): Promise<void> {
  if (opened !== openForm) {
    if (!(error instanceof RecordLeft)) toasts.show(t('panel.records.leftFailed'), 'error')

    return
  }

  const found = recordConflict(error)
  const holder = recordHolder(error)

  // Someone saved the record since it was read: the notice above the form offers the ways out.
  if (found) {
    conflict.value = found

    return
  }

  if (holder !== null) {
    lockRefusal = t('panel.records.locked', { name: holder })
    message.value = lockRefusal

    return
  }

  // A conversion may have started since the schema was read: reading it
  // again shows the notice. The form refreshes then, so the error comes after.
  if (error instanceof ApiError && WRITE_LOCKS.includes(error.reason ?? '')) {
    await schema.load()
    await nextTick()
  }

  capture(error)

  // Publishing refused for a language the record lacks: the notice above
  // the form offers to add it.
  if (missingIn(errors.value)) {
    message.value = t('panel.records.missingLocales', { names: missingNames.value })
  }

  await focusFirstError()
}

/**
 * Shows the language, the tab, and the groups of the invalid values, and
 * moves focus to the first one.
 */
async function focusFirstError(): Promise<void> {
  const firstLocale = recordLocales.value.find((code) => localeHasErrors(code))
  const sharedFieldHasError = Object.keys(errors.value).some((key) => isFieldKey(key))
  const failing = invalidSections.value

  if (firstLocale && !sharedFieldHasError) {
    locale.value = firstLocale
  }

  const firstTab = tabs.value.find((tab) => failing.has(tab.id))

  if (firstTab && !failing.has(activeTab.value)) {
    activeTab.value = firstTab.id
  }

  openGroups.value = new Set([...openGroups.value, ...failing])

  await nextTick()
  form.value?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
}

/**
 * Whether an error key names a field as a whole, not one of its languages:
 * a field, or a place inside the blocks of a shared one (`sections.0.title`).
 */
function isFieldKey(key: string): boolean {
  return (
    model.value?.fields.some(
      (field) => field.apiKey === key || (!field.localized && key.startsWith(`${field.apiKey}.`)),
    ) === true
  )
}

useShortcut('s', () => {
  if (model.value && can.value.save && !locked.value) void run('save')
})
useShortcut('.', () => void togglePanel())
</script>

<template>
  <section
    v-if="model"
    class="record"
    :class="{ 'record--collapsed': panelHidden, 'record--bar': actionsPlace === 'bar' }"
    :aria-busy="loading"
  >
    <div ref="main" class="record__main">
      <div ref="toolbar" class="record__toolbar">
        <PageColumn beside-panel>
          <div class="record__toolbar-row" :class="{ 'record__toolbar-row--tabs': showLocaleTabs }">
            <div class="record__switcher">
              <template v-if="!showLocaleTabs">
                <template v-if="loading">
                  <AppSkeleton
                    v-if="showSkeleton"
                    class="record__title-skeleton"
                    width="16rem"
                    height="1.5rem"
                  />
                </template>
                <div v-else class="record__heading record__heading--toolbar">
                  <h1 class="record__title">{{ heading }}</h1>
                  <StatusBadge
                    v-if="record && phone"
                    :status="record.status"
                    :unsaved="dirty"
                    :publish-on-save="model.publishOnSave"
                  />
                </div>
              </template>
              <PanelTabs
                v-if="showLocaleTabs"
                v-model="locale"
                class="record__locales"
                id-prefix="record-locale"
                controls="record-form"
                :label="t('panel.records.language')"
                :tabs="localeOptions"
              >
                <template #tab="{ tab }">
                  <span class="record__locale-label">
                    <span class="record__locale-name">{{ tab.label }}</span>
                    <span class="record__locale-code" aria-hidden="true">{{ tab.value }}</span>
                  </span>
                  <template v-if="localeOptions.find((item) => item.value === tab.value)?.hidden">
                    <span class="record__locale-hidden" aria-hidden="true" />
                    <span class="visually-hidden">{{ t('panel.languages.statuses.hidden') }}</span>
                  </template>
                  <template v-if="!session.canEditLocale(tab.value)">
                    <AppIcon class="record__locale-lock" :icon="Lock" :size="12" />
                    <span class="visually-hidden">{{ t('panel.records.readOnly.tab') }}</span>
                  </template>
                  <template v-if="localeHasErrors(tab.value)">
                    <span class="record__locale-error" aria-hidden="true" />
                    <span class="visually-hidden">{{ t('panel.records.localeHasErrors') }}</span>
                  </template>
                  <template v-else-if="localeHasChanges(tab.value)">
                    <span class="record__locale-changed" aria-hidden="true" />
                    <span class="visually-hidden">{{ t('panel.common.hasChanges') }}</span>
                  </template>
                </template>
              </PanelTabs>
              <span v-if="showLocaleTabs" class="record__locale-actions">
                <AppTooltip
                  v-if="can.languages && addable.length > 0"
                  :text="t('panel.records.addLocale.open')"
                >
                  <AppButton
                    variant="ghost"
                    size="icon"
                    :disabled="locked"
                    :aria-label="t('panel.records.addLocale.open')"
                    @click="addingLocale = true"
                  >
                    <AppIcon :icon="Plus" />
                  </AppButton>
                </AppTooltip>
              </span>
            </div>
            <span class="record__toolbar-actions">
              <component
                :is="recordSession()?.component"
                v-if="sessionProps && recordSession()"
                :key="sessionProps.recordId"
                v-bind="sessionProps"
              />
              <template v-if="recordActionProps && loadProblem === null">
                <component
                  :is="action.component"
                  v-for="action in registries.recordActions.all()"
                  :key="action.name"
                  v-bind="recordActionProps"
                />
              </template>
              <ActionMenu
                v-if="menuItems.length > 0"
                :label="t('panel.records.menu')"
                :items="menuItems"
                :disabled="
                  markingInitialData || keepSamples.progress.value !== null || busy !== null
                "
                @select="selectMenuItem"
              />
              <AppTooltip
                v-if="loadProblem === null"
                :text="`${panelLabel} (${shortcutLabel('.')})`"
                align="end"
              >
                <AppButton
                  ref="panelToggle"
                  variant="ghost"
                  size="icon"
                  aria-controls="record-panel"
                  :aria-expanded="panelShown"
                  :aria-label="panelLabel"
                  :aria-keyshortcuts="shortcutAria('.')"
                  @click="togglePanel"
                >
                  <AppIcon :icon="PanelRight" />
                </AppButton>
              </AppTooltip>
            </span>
          </div>
        </PageColumn>
      </div>

      <PageColumn class="record__body" beside-panel>
        <template v-if="showLocaleTabs">
          <template v-if="loading">
            <AppSkeleton
              v-if="showSkeleton"
              class="record__title-skeleton"
              width="45%"
              height="1.5rem"
            />
          </template>
          <div v-else class="record__heading">
            <h1 class="record__title">{{ heading }}</h1>
            <StatusBadge
              v-if="record && phone"
              :status="record.status"
              :unsaved="dirty"
              :publish-on-save="model.publishOnSave"
            />
          </div>
        </template>

        <AppNotice v-if="convertingField" class="record__notice" tone="warning">
          {{
            convertingBlock
              ? t('panel.conversion.recordNoticeBlock', {
                  name: convertingField.label,
                  block: convertingBlock.label,
                })
              : t('panel.conversion.recordNotice', { name: convertingField.label })
          }}
        </AppNotice>
        <AppNotice v-else-if="migrating" class="record__notice" tone="warning">
          {{ t('panel.conversion.migratingNotice') }}
        </AppNotice>
        <AppNotice v-if="hold" class="record__notice" tone="warning" :icon="Lock">
          {{ hold.message }}
          <template v-if="hold.action" #actions>
            <AppButton variant="secondary" @click="hold.action.run()">
              {{ hold.action.label }}
            </AppButton>
          </template>
        </AppNotice>
        <RecordConflictNotice
          v-if="conflict"
          class="record__notice"
          :conflict="conflict"
          :disabled="busy !== null"
          @reload="retry"
          @overwrite="overwrite"
        />
        <AppNotice
          v-if="!loading && !loadProblem && readOnlyNote"
          class="record__notice"
          :icon="Lock"
        >
          {{ readOnlyNote }}
        </AppNotice>
        <AppNotice
          v-if="!loading && !loadProblem && missing.length > 0"
          class="record__notice"
          tone="warning"
          :icon="Languages"
        >
          {{ t('panel.records.missingLocales', { names: missingNames }) }}
          <template v-if="can.languages && addable.length > 0" #actions>
            <AppButton variant="secondary" :disabled="locked" @click="addingLocale = true">
              {{ t('panel.records.addMissingLocale') }}
            </AppButton>
          </template>
        </AppNotice>
        <p v-if="message" class="record__error" role="alert">{{ message }}</p>

        <EmptyState
          v-if="loadProblem"
          role="alert"
          :icon="FileX"
          :title="
            t(
              loadProblem === 'missing'
                ? 'panel.records.recordMissing'
                : 'panel.records.recordLoadFailed',
            )
          "
        >
          <template #action>
            <AppButton v-if="loadProblem === 'failed'" @click="retry">
              {{ t('panel.records.retry') }}
            </AppButton>
            <RouterLink
              v-if="model.kind !== 'singleton'"
              :to="{ name: 'records', params: { model: model.apiKey } }"
            >
              {{ t('panel.records.backToList', { model: model.label }) }}
            </RouterLink>
          </template>
        </EmptyState>
        <div v-else-if="loading" class="record__fields">
          <template v-if="showSkeleton">
            <div v-for="field in model.fields.slice(0, 6)" :key="field.id" class="record__field">
              <AppSkeleton width="6rem" />
              <AppSkeleton class="record__control-skeleton" height="var(--control-height)" />
            </div>
          </template>
        </div>
        <form
          v-else
          id="record-form"
          ref="form"
          class="record__fields"
          :role="showLocaleTabs ? 'tabpanel' : undefined"
          :aria-labelledby="showLocaleTabs ? `record-locale-${locale}` : undefined"
          novalidate
          @submit.prevent="can.save && run('save')"
        >
          <RecordForm
            v-model="values"
            v-model:active-tab="activeTab"
            v-model:open-groups="openGroups"
            :model="model"
            :locale="locale"
            :primary-locale="recordPrimary"
            :locales="recordLocales"
            :record-id="record?.id ?? null"
            :show-locale="localeCodes.length > 1"
            :show-codes="session.can('schema.manage')"
            :follows="record?.published == null"
            :errors="errors"
            :changes="changes"
            :field-error="fieldError"
            :editable="editable"
            @unreadable="setUnreadable"
          />
        </form>
      </PageColumn>

      <div v-if="actionsPlace === 'bar'" ref="bar" class="record__bar">
        <PageColumn class="record__bar-row" beside-panel>
          <StatusBadge
            v-if="record && !phone"
            class="record__bar-status"
            :status="record.status"
            :unsaved="dirty"
            :publish-on-save="model.publishOnSave"
          />
          <AppTooltip v-if="canPreview" :text="t('panel.records.preview')">
            <AppButton
              variant="secondary"
              :busy="busy === 'preview'"
              :disabled="locked"
              @click="openPreview"
            >
              <AppIcon :icon="Eye" />
              <span class="record__bar-preview">{{ t('panel.records.preview') }}</span>
            </AppButton>
          </AppTooltip>
          <AppButton
            v-if="can.saveAndPublish"
            :busy="busy === 'save'"
            :disabled="locked"
            :aria-keyshortcuts="shortcutAria('s')"
            @click="run('save')"
          >
            {{ t('panel.records.saveNow') }}
            <kbd class="record__kbd record__kbd--primary record__bar-kbd" aria-hidden="true">{{
              shortcutLabel('s')
            }}</kbd>
          </AppButton>
          <template v-else>
            <AppButton
              v-if="can.save"
              variant="secondary"
              :class="{ 'record__save--unsaved': dirty }"
              :busy="busy === 'save'"
              :disabled="locked"
              :aria-keyshortcuts="shortcutAria('s')"
              @click="run('save')"
            >
              {{ t('panel.records.save') }}
              <kbd class="record__kbd record__bar-kbd" aria-hidden="true">{{
                shortcutLabel('s')
              }}</kbd>
            </AppButton>
            <AppButton
              v-if="can.publish"
              :busy="busy === 'publish'"
              :disabled="locked || publishing === 'published'"
              @click="run('publish')"
            >
              <AppIcon :icon="Send" />
              {{ t(`panel.records.${publishing}`) }}
            </AppButton>
          </template>
        </PageColumn>
      </div>
    </div>

    <Teleport to="body" :disabled="!narrow">
      <div v-if="drawer" class="record__backdrop" @click="closeDrawer" />
      <aside
        id="record-panel"
        ref="sidePanel"
        class="record__panel"
        :hidden="panelHidden"
        :role="narrow ? 'dialog' : undefined"
        :aria-modal="narrow ? 'true' : undefined"
        :aria-label="t('panel.records.details')"
        :tabindex="narrow ? -1 : undefined"
        @keydown.esc="closeDrawer"
      >
        <div v-if="narrow" class="record__drawer-header">
          <h2 class="record__drawer-title">{{ t('panel.records.details') }}</h2>
          <AppButton
            variant="ghost"
            size="icon"
            :aria-label="t('panel.common.close')"
            @click="closeDrawer"
          >
            <AppIcon :icon="X" />
          </AppButton>
        </div>
        <div
          v-if="actionsPlace === 'panel' && (can.save || can.publish || canPreview)"
          class="record__panel-actions"
        >
          <AppButton
            v-if="can.saveAndPublish"
            block
            :busy="busy === 'save'"
            :disabled="locked"
            :aria-keyshortcuts="shortcutAria('s')"
            @click="run('save')"
          >
            {{ t('panel.records.saveNow') }}
            <kbd class="record__kbd record__kbd--primary" aria-hidden="true">{{
              shortcutLabel('s')
            }}</kbd>
          </AppButton>
          <template v-else>
            <AppButton
              v-if="can.publish"
              block
              :busy="busy === 'publish'"
              :disabled="locked || publishing === 'published'"
              @click="run('publish')"
            >
              <AppIcon :icon="Send" />
              {{ t(`panel.records.${publishing}`) }}
            </AppButton>
            <AppButton
              v-if="can.save"
              variant="secondary"
              :class="{ 'record__save--unsaved': dirty }"
              block
              :busy="busy === 'save'"
              :disabled="locked"
              :aria-keyshortcuts="shortcutAria('s')"
              @click="run('save')"
            >
              {{ t('panel.records.save') }}
              <kbd class="record__kbd" aria-hidden="true">{{ shortcutLabel('s') }}</kbd>
            </AppButton>
          </template>
          <AppButton
            v-if="canPreview"
            variant="secondary"
            block
            :busy="busy === 'preview'"
            :disabled="locked"
            @click="openPreview"
          >
            <AppIcon :icon="Eye" />
            {{ t('panel.records.preview') }}
          </AppButton>
        </div>

        <section class="record__panel-section" aria-labelledby="record-info-title">
          <h2 id="record-info-title" class="record__panel-title">
            {{ t('panel.records.info.title') }}
          </h2>
          <dl v-if="loading" class="record__meta">
            <template v-if="showSkeleton">
              <div v-for="row in 4" :key="row" class="record__meta-row">
                <dt><AppSkeleton width="4rem" /></dt>
                <dd><AppSkeleton width="6rem" /></dd>
              </div>
            </template>
          </dl>
          <dl v-else-if="record" class="record__meta">
            <div class="record__meta-row">
              <dt>{{ t('panel.records.info.id') }}</dt>
              <dd class="record__id">
                <AppTooltip class="record__id-tip" :text="record.id" truncated>
                  <code class="record__id-value">{{ record.id }}</code>
                </AppTooltip>
                <AppTooltip :text="t('panel.records.info.copyId')">
                  <AppButton
                    variant="ghost"
                    size="icon"
                    class="record__copy"
                    :aria-label="t('panel.records.info.copyId')"
                    @click="copyId"
                  >
                    <AppIcon :icon="copied ? Check : Copy" :size="14" />
                  </AppButton>
                </AppTooltip>
                <span class="visually-hidden" role="status">{{
                  copied ? t('panel.records.info.copied') : ''
                }}</span>
              </dd>
            </div>
            <div class="record__meta-row record__meta-row--status">
              <dt>{{ t('panel.records.status') }}</dt>
              <dd class="record__status">
                <StatusBadge
                  :status="record.status"
                  :unsaved="dirty"
                  :publish-on-save="model.publishOnSave"
                  split
                />
                <AppTooltip
                  v-if="initialData && schema.status.value?.editable"
                  v-slot="{ id }"
                  :text="t('panel.records.initialData.help')"
                >
                  <span tabindex="0" :aria-describedby="id" class="record__initial-data">
                    <AppIcon :icon="DatabaseZap" :size="12" />
                    {{ t('panel.records.initialData.badge') }}
                  </span>
                </AppTooltip>
              </dd>
            </div>
            <div class="record__meta-row">
              <dt>{{ t('panel.records.created') }}</dt>
              <dd>{{ dates.dateTime(record.meta.createdAt) }}</dd>
            </div>
            <div class="record__meta-row">
              <dt>{{ t('panel.records.info.createdBy') }}</dt>
              <dd class="record__editor">
                <span
                  v-if="editors.createdBy"
                  class="record__avatar"
                  :style="
                    editors.createdBy.type === 'token'
                      ? undefined
                      : { background: avatarColor(editorName(editors.createdBy)) }
                  "
                  aria-hidden="true"
                >
                  <AppIcon v-if="editors.createdBy.type === 'token'" :icon="KeyRound" :size="10" />
                  <template v-else>{{ initials(editorName(editors.createdBy)) }}</template>
                </span>
                {{ editorName(editors.createdBy) }}
              </dd>
            </div>
            <div class="record__meta-row">
              <dt>{{ t('panel.records.info.updated') }}</dt>
              <dd>{{ dates.dateTime(record.meta.updatedAt) }}</dd>
            </div>
            <div class="record__meta-row">
              <dt>{{ t('panel.records.info.updatedBy') }}</dt>
              <dd class="record__editor">
                <span
                  v-if="editors.updatedBy"
                  class="record__avatar"
                  :style="
                    editors.updatedBy.type === 'token'
                      ? undefined
                      : { background: avatarColor(editorName(editors.updatedBy)) }
                  "
                  aria-hidden="true"
                >
                  <AppIcon v-if="editors.updatedBy.type === 'token'" :icon="KeyRound" :size="10" />
                  <template v-else>{{ initials(editorName(editors.updatedBy)) }}</template>
                </span>
                {{ editorName(editors.updatedBy) }}
              </dd>
            </div>
          </dl>
          <p v-else class="record__empty">{{ t('panel.records.notSaved') }}</p>
        </section>

        <section
          v-if="record && !loading"
          class="record__panel-section"
          aria-labelledby="record-published-title"
        >
          <h2 id="record-published-title" class="record__panel-title">
            {{ t('panel.records.info.published') }}
          </h2>
          <dl class="record__meta">
            <div class="record__meta-row">
              <dt>{{ t('panel.records.info.firstPublished') }}</dt>
              <dd>
                {{
                  record.meta.firstPublishedAt ? dates.dateTime(record.meta.firstPublishedAt) : '—'
                }}
              </dd>
            </div>
            <div class="record__meta-row">
              <dt>{{ t('panel.records.lastPublished') }}</dt>
              <dd>{{ record.meta.publishedAt ? dates.dateTime(record.meta.publishedAt) : '—' }}</dd>
            </div>
          </dl>
        </section>

        <RecordSchedule
          v-if="record && !loading"
          v-model:schedule="schedule"
          class="record__panel-section"
          :record-id="record.id"
          :model="model"
          :can-publish="can.publish"
          :disabled="locked"
        />

        <section
          v-if="record && !loading"
          class="record__panel-section"
          aria-labelledby="record-history-title"
        >
          <h2 id="record-history-title" class="record__panel-title">
            {{ t('panel.records.history.title') }}
          </h2>
          <AppButton variant="secondary" @click="historyOpen = true">
            <AppIcon :icon="History" />
            {{ t('panel.records.history.open') }}
          </AppButton>
        </section>

        <section
          v-if="record && !loading"
          class="record__panel-section"
          aria-labelledby="record-links-title"
        >
          <h2 id="record-links-title" class="record__panel-title">
            {{ t('panel.records.info.links') }}
            <span v-if="links" class="record__count">{{ links.total }}</span>
          </h2>
          <p v-if="linksFailed" class="record__empty">{{ t('panel.records.info.linksFailed') }}</p>
          <template v-else-if="links">
            <ul v-if="links.links.length > 0" class="record__links">
              <li v-for="link in links.links" :key="link.record.id" class="record__link">
                <AppIcon
                  class="record__link-icon"
                  :icon="MODEL_KIND_ICONS[schema.modelById(link.modelId)?.kind ?? 'collection']"
                  :size="14"
                />
                <RouterLink
                  class="record__link-title"
                  :to="{
                    name: 'record',
                    params: { model: link.record.model, id: link.record.id },
                  }"
                  >{{ linkTitle(link) }}</RouterLink
                >
                <span class="record__link-model">{{
                  schema.modelById(link.modelId)?.label ?? link.record.model
                }}</span>
              </li>
            </ul>
            <p v-else class="record__empty">{{ t('panel.records.info.noLinks') }}</p>
            <p v-if="links.total > links.links.length" class="record__empty">
              {{ t('panel.records.info.moreLinks', { n: links.total - links.links.length }) }}
            </p>
          </template>
          <AppSkeleton v-else-if="showSkeleton" width="8rem" />
        </section>

        <div v-if="record && (can.publish || can.delete)" ref="danger" class="record__panel-danger">
          <AppButton
            v-if="can.publish && record.status !== 'draft'"
            class="record__danger"
            variant="secondary"
            block
            :busy="busy === 'unpublish'"
            :disabled="locked"
            @click="confirmingUnpublish = true"
          >
            <AppIcon :icon="EyeOff" />
            {{ t('panel.records.unpublish') }}
          </AppButton>
          <AppButton
            v-if="can.delete && model.kind !== 'singleton'"
            class="record__danger"
            variant="secondary"
            block
            :busy="busy === 'delete'"
            :disabled="locked"
            @click="confirmingDelete = true"
          >
            <AppIcon :icon="Trash2" />
            {{ t('panel.records.delete') }}
          </AppButton>
        </div>
      </aside>
    </Teleport>

    <RecordHistory
      v-if="record"
      v-model:open="historyOpen"
      :record="record"
      :model="model"
      :can-restore="can.save"
      :dirty="dirty"
      @restored="restored"
      @reload="retry"
    />
    <AddLocaleDialog
      v-model:open="addingLocale"
      :available="addable"
      :sources="sources"
      :current="locale"
      :unsaved="unsaved"
      :busy="busy === 'locales'"
      :error="addError"
      @add="addLocale"
    />
    <ConfirmDialog
      v-model:open="confirmingRemoval"
      :title="t('panel.records.removeLocale.title', { name: localeName(removingLocale ?? '') })"
      :action="t('panel.records.removeLocale.confirm', { name: localeName(removingLocale ?? '') })"
      :busy="busy === 'locales'"
      @confirm="removeLocale"
    >
      <p>{{ t('panel.records.removeLocale.text', { name: localeName(removingLocale ?? '') }) }}</p>
      <p v-if="unsaved">{{ t('panel.records.unsavedFirst') }}</p>
    </ConfirmDialog>
    <ConfirmDialog
      v-model:open="confirmingDelete"
      :title="t('panel.confirm.deleteTitle', { name: heading })"
      :action="t('panel.records.deleteAction')"
      :busy="busy === 'delete'"
      @confirm="run('delete')"
    >
      <p>{{ t('panel.records.deleteText') }}</p>
      <p v-if="deleteLinks > 0">{{ t('panel.records.deleteLinks', deleteLinks) }}</p>
      <p>{{ t('panel.confirm.permanent') }}</p>
    </ConfirmDialog>
    <ConfirmDialog
      v-model:open="confirmingUnpublish"
      tone="neutral"
      :title="t('panel.records.unpublishTitle', { name: heading })"
      :action="t('panel.records.unpublish')"
      :busy="busy === 'unpublish'"
      @confirm="run('unpublish')"
    >
      <p>{{ t('panel.records.unpublishText') }}</p>
    </ConfirmDialog>
    <ConfirmDialog
      v-model:open="confirmingKeep"
      tone="neutral"
      :title="t('panel.samples.keep.title', { n: 1 }, 1)"
      :action="t('panel.samples.keep.action')"
      :busy="keepSamples.progress.value !== null"
      @confirm="keepSample"
    >
      <p>{{ t('panel.samples.keep.text', { n: 1 }, 1) }}</p>
    </ConfirmDialog>
    <ConfirmDialog
      v-model:open="confirmingLeave"
      :title="t('panel.records.leave.title')"
      :action="t('panel.records.leave.confirm')"
      @confirm="leave"
    >
      <p>{{ t('panel.records.leave.text') }}</p>
    </ConfirmDialog>
  </section>
  <PageColumn v-else>
    <p class="record__empty record__empty--page">{{ t('panel.models.missing') }}</p>
  </PageColumn>
</template>

<style lang="scss" scoped>
@use '../../styles/tabs';

.record {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 18.75rem;
  height: 100%;

  &--collapsed {
    grid-template-columns: minmax(0, 1fr);
  }

  // Keeps a focused control above the bottom bar, whichever element scrolls
  // (WCAG 2.4.11): the form here, the page on narrow screens.
  &--bar {
    --record-bar-height: 3.5rem;
    --record-bar-space: calc(
      var(--record-bar-height) + env(safe-area-inset-bottom) + var(--space-xs)
    );
  }

  &--bar &__main {
    scroll-padding-bottom: var(--record-bar-space);
  }

  &--bar &__fields :deep(*) {
    scroll-margin-bottom: var(--record-bar-space);
  }

  // A control reached by focus stays clear of the sticky toolbar and tabs.
  &__fields :deep(*) {
    scroll-margin-top: var(--sticky-tabs-top, 0px);
  }

  // The form and the panel scroll on their own, so each is the containing
  // block of what it positions: a visually hidden input at the end of a long
  // form would otherwise stretch the screen around them, which scrolls too.
  &__main,
  &__panel {
    position: relative;
  }

  &__main {
    display: flex;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
    overflow-y: auto;

    @include tabs.where-sticky {
      scroll-padding-top: tabs.$row-clearance;
    }
  }

  &__toolbar {
    position: sticky;
    top: 0;
    z-index: 2;
    padding-top: var(--space-xs);
    background: var(--color-background);
  }

  // The languages and the status, then the actions. When the actions do not
  // fit, they wrap above, so the tabs keep sitting on the row's hairline.
  &__toolbar-row {
    display: flex;
    flex-wrap: wrap-reverse;
    gap: var(--space-2xs) var(--space-s);
    align-items: center;
    min-height: 2.75rem;

    &--tabs {
      border-bottom: 1px solid var(--color-border);
    }
  }

  &__switcher {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    align-self: stretch;
    min-width: 0;
  }

  &__locales {
    align-self: stretch;
  }

  &__locale-actions {
    display: flex;
    gap: var(--space-2xs);
    align-items: center;
  }

  // Name and code share one line box, so they keep the same baseline
  // however different their sizes are.
  &__locale-code {
    margin-left: 0.375rem;
    font-size: var(--text-s);
    font-weight: 400;
    color: var(--color-faint);
    text-transform: uppercase;

    &::before {
      content: '· ';
    }
  }

  &__toolbar-actions {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    margin-left: auto;
  }

  // Fixed to the bottom while the form scrolls; in the flow, so it never
  // covers the last field.
  &__bar {
    position: sticky;
    bottom: 0;
    z-index: 2;
    padding-bottom: env(safe-area-inset-bottom);
    background: var(--color-background);
    border-top: 1px solid var(--color-border);
  }

  &__bar-row {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    justify-content: flex-end;
    min-height: var(--record-bar-height);
  }

  // The status sits on the left of the bar, the actions on the right.
  &__bar-status {
    margin-right: auto;
  }

  &__locale-hidden,
  &__locale-error,
  &__locale-changed {
    display: inline-block;
    width: 0.3125rem;
    height: 0.3125rem;
    border-radius: 50%;
  }

  &__locale-hidden {
    border: 1px solid currentcolor;
    opacity: 0.7;
  }

  &__locale-error {
    background: var(--color-danger);
  }

  &__locale-changed {
    background: var(--color-accent);
  }

  &__locale-lock {
    flex: none;
    color: var(--color-faint);
  }

  // As far below the languages as a screen's title is below the top bar
  // (`PageHeader`); without languages, the title sits in the toolbar.
  &__body {
    flex: 1;
    padding-top: var(--page-header-top);
    padding-bottom: 5rem;
  }

  // The title and, on a phone, the status, which wraps below a long title.
  &__heading {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-2xs) var(--space-s);
    align-items: center;
    min-width: 0;
    margin: 0 0 var(--space-l);

    // Without languages, the title takes the toolbar's row, where the tabs
    // would be, so it starts as close to the top bar as other screens' titles.
    &--toolbar {
      margin: 0;
      padding-block: var(--space-2xs);
    }
  }

  &__title {
    min-width: 0;
    margin: 0;
    font-size: var(--text-2xl);
    line-height: 1.25;
    letter-spacing: -0.015em;
    overflow-wrap: anywhere;
  }

  &__title-skeleton {
    margin: 0.25rem 0 var(--space-l);

    .record__switcher & {
      margin: 0;
    }
  }

  &__error {
    margin: 0 0 var(--space-m);
    color: var(--color-danger);
  }

  &__notice {
    margin: 0 0 var(--space-m);
  }

  &__fields {
    display: grid;
    gap: var(--space-l);
  }

  &__field {
    display: grid;
    gap: 0.375rem;
  }

  &__control-skeleton {
    border-radius: var(--radius-m);
  }

  &__empty {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);

    &--page {
      padding: var(--space-l) 0;
    }
  }

  &__panel {
    display: flex;
    flex-direction: column;
    gap: 1.25rem;
    min-height: 0;
    padding: 1.25rem;
    overflow-y: auto;
    border-left: 1px solid var(--color-border);

    &[hidden] {
      display: none;
    }
  }

  &__panel-section + &__panel-section {
    padding-top: 1.25rem;
    border-top: 1px solid var(--color-border);
  }

  &__panel-actions {
    display: grid;
    gap: var(--space-xs);
  }

  &__kbd {
    font-family: var(--font-sans);
    font-size: var(--text-xs);
    font-weight: 400;
    color: var(--color-faint);

    &--primary {
      color: inherit;
      opacity: 0.7;
    }
  }

  // Save draft asks for attention while the form holds unsaved changes;
  // Publish keeps its look as the main action.
  & &__save--unsaved {
    color: var(--color-accent-text);
    background: var(--color-accent-soft);
    border-color: var(--color-accent);
  }

  &__panel-title {
    display: flex;
    gap: var(--space-2xs);
    align-items: center;
    margin: 0 0 var(--space-xs);
    font-size: var(--text-xs);
    font-weight: 600;
    letter-spacing: 0;
    color: var(--color-faint);
  }

  &__count {
    padding: 0 0.375rem;
    font-variant-numeric: tabular-nums;
    background: var(--color-neutral-soft);
    border-radius: 999px;
  }

  // The ID fills its row beside its label, cut with an ellipsis; the whole of
  // it is copied.
  &__id {
    flex: 1 1 0;
    gap: var(--space-2xs);
    align-items: center;
    min-width: 0;
  }

  &__id-tip {
    min-width: 0;
  }

  &__id-value {
    overflow: hidden;
    font-size: var(--text-xs);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  & &__copy {
    flex: none;
    width: var(--control-height-compact);
    height: var(--control-height-compact);
  }

  &__editor {
    gap: 0.375rem;
    align-items: center;
  }

  &__avatar {
    display: inline-grid;
    flex: none;
    place-items: center;
    width: 1rem;
    height: 1rem;
    font-size: 0.5625rem;
    font-weight: 600;
    color: #fff;
    background: var(--color-muted);
    border-radius: 50%;
  }

  &__links {
    display: grid;
    gap: var(--space-2xs);
    margin: 0;
    padding: 0;
    font-size: var(--text-s);
    list-style: none;
  }

  &__link {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    gap: 0 var(--space-xs);
    align-items: center;
  }

  &__link-icon {
    color: var(--color-faint);
  }

  &__link-title {
    overflow: hidden;
    color: var(--color-text);
    text-decoration: none;
    text-overflow: ellipsis;
    white-space: nowrap;

    &:hover {
      text-decoration: underline;
    }
  }

  &__link-model {
    grid-column: 2;
    font-size: var(--text-xs);
    color: var(--color-faint);
  }

  &__meta {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 0.375rem;
    margin: 0;
    font-size: var(--text-s);
  }

  // Each row sizes on its own: a value that does not fit beside its label
  // moves below it, right-aligned, instead of every value sharing the width
  // the longest label leaves.
  &__meta-row {
    display: flex;
    flex-wrap: wrap;
    gap: 0.125rem var(--space-s);
    align-items: center;
    justify-content: space-between;

    dt {
      color: var(--color-faint);
      white-space: nowrap;
    }

    dd {
      display: flex;
      justify-content: flex-end;
      min-width: 0;
      max-width: 100%;
      margin: 0 0 0 auto;
      color: var(--color-muted);
      text-align: right;
    }
  }

  // The label lines up with the first of the stacked status pills.
  &__meta-row--status {
    align-items: flex-start;
  }

  // The status keeps to its label's line while the badge fits there, and
  // moves below it when it does not; the initial-data mark goes under it.
  &__status {
    flex: 1 1 0;
    min-width: auto;
    flex-wrap: wrap;
    gap: var(--space-2xs) var(--space-xs);
    align-items: center;
  }

  &__initial-data {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    font-size: var(--text-xs);
    color: var(--color-muted);
    white-space: nowrap;
  }

  &__panel-danger {
    display: grid;
    gap: var(--space-xs);
    margin-top: auto;
    padding-top: 1.25rem;
    border-top: 1px solid var(--color-border);
  }

  & &__danger {
    &:hover:not(:disabled) {
      color: var(--color-danger);
    }
  }
}

// On narrow screens the page scrolls, not the form, and the bottom bar
// stays at the bottom however short the form is.
@media (width < 64rem) {
  .record {
    display: flex;
    flex-direction: column;
    height: auto;
    min-height: 100%;

    &__main {
      flex: 1 0 auto;
      overflow: visible;
    }

    &__bar {
      margin-top: auto;
    }

    &__backdrop {
      position: fixed;
      inset: 0;
      z-index: 40;
      background: rgb(0 0 0 / 35%);
    }

    // The drawer's title and its close button, for touch screens and
    // anyone who does not reach for Escape.
    &__drawer-header {
      display: flex;
      gap: var(--space-xs);
      align-items: center;
      justify-content: space-between;
      margin: calc(var(--space-2xs) * -1) calc(var(--space-xs) * -1) 0 0;
    }

    &__drawer-title {
      margin: 0;
      font-size: var(--text-m);
      font-weight: 600;
    }

    // The drawer, over the page from the right edge (`narrow`).
    &__panel {
      position: fixed;
      inset: 0 0 0 auto;
      z-index: 50;
      width: min(20rem, 85vw);
      padding-bottom: calc(1.25rem + env(safe-area-inset-bottom));
      background: var(--color-background);
      border-left: 0;
      box-shadow: var(--shadow-overlay);
      animation: record-panel-in 0.16s ease-out;

      &:focus {
        outline: none;
      }
    }
  }
}

@keyframes record-panel-in {
  from {
    transform: translateX(100%);
  }
}

// On narrow screens a language tab shows its code, and the bottom bar its
// actions alone: Preview its icon, and no shortcuts for a touch screen. The
// names stay for screen readers; the status is beside the title.
@media (width < 40rem) {
  .record {
    &__bar-preview {
      position: absolute;
      width: 1px;
      height: 1px;
      overflow: hidden;
      clip-path: inset(50%);
      white-space: nowrap;
    }

    &__bar-kbd {
      display: none;
    }

    &__locale-name {
      position: absolute;
      width: 1px;
      height: 1px;
      overflow: hidden;
      clip-path: inset(50%);
      white-space: nowrap;
    }

    &__locale-code {
      margin-left: 0;
      font-size: inherit;
      color: inherit;

      &::before {
        content: none;
      }
    }
  }
}
</style>
