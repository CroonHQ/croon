<script setup lang="ts">
import {
  Columns3,
  Info,
  PanelTop,
  Plus,
  RefreshCw,
  Rows3,
  Settings2,
  TextCursorInput,
} from '@lucide/vue'
import Sortable from 'sortablejs'
import { computed, nextTick, onBeforeUnmount, provide, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { operation } from '../../shared/api'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import SchemaStateNotice from '../components/SchemaStateNotice.vue'
import AppTabs from '../../shared/components/AppTabs.vue'
import ConfirmDialog from '../../shared/components/ConfirmDialog.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import { useKeyboardReorder } from '../../shared/reorder'
import { useSession } from '../auth/session'
import ActionMenu, { type ActionMenuItem } from '../components/ActionMenu.vue'
import ConversionDialog from '../components/ConversionDialog.vue'
import FieldDialog from '../components/FieldDialog.vue'
import ModelDialog from '../components/ModelDialog.vue'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import { listColumns } from '../content/listColumns'
import ModelApiPanel from '../contentApi/ModelApiPanel.vue'
import { isActive, progressPercent, type ConversionJob } from '../schema/conversion'
import {
  containerOf,
  containersFor,
  idOf,
  isSection,
  itemsOf,
  layoutOf,
  moveItem,
  removeSection,
  sectionsOf,
  siblingsOf,
} from '../schema/layout'
import { registries } from '../registries'
import { areaOf, isContentKind } from '../schema/modelKinds'
import { finishDeletion, unfinishedDeletions, type ModelDeletionJob } from '../schema/modelDeletion'
import type { Field, LayoutItem, Model, Section, SectionKind } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'
import { useRouteTab } from '../useRouteTab'
import { layoutBuilderKey, type Place } from './context'
import { layoutError } from './layoutError'
import LayoutList from './LayoutList.vue'
import LayoutTab from './LayoutTab.vue'
import ListColumnsDialog from './ListColumnsDialog.vue'
import SectionDialog from './SectionDialog.vue'

/**
 * The model builder: the model's layout and its settings in a side panel,
 * with the columns of its record list. Like the record editor, fields and
 * groups at the top come first, then the tabs; unlike it, every tab shows
 * as a section of its own, one under another, so the whole form is in view.
 * Fields drag by their handle between the top level, groups, and tabs;
 * groups between the top level and tabs; tabs among themselves by their
 * header's handle. From the keyboard, a handle picks its item up and the
 * arrow keys move it among its siblings (`shared/reorder.ts`), and each item
 * has a "⋯" menu that moves it (up, down, to another place), edits it, or
 * deletes it after asking; deleting a field of a model with records asks
 * to type its name, since its values go with it. A new arrangement shows
 * at once and is kept while it saves through `models.update`; if saving
 * fails, the stored one returns. A field conversion that has not ended
 * shows as a banner whose button resumes it; so does a deletion of the
 * model with its records left halfway, whose button finishes it. A block's builder notes the
 * fields that place blocks in records. Models that sites read also have
 * an API tab (`?tab=api`) with Content API examples to copy and try.
 */
const props = defineProps<{
  model: Model
}>()

const { t } = useI18n()
const session = useSession()
const router = useRouter()
const schema = useSchema()
const toasts = useToasts()

const root = useTemplateRef('root')
const editingField = ref<Field | undefined>()
const fieldSection = ref<string | null>(null)
const fieldDialogOpen = ref(false)
const editingSection = ref<Section | undefined>()
const newSectionKind = ref<SectionKind>('group')
const sectionDialogOpen = ref(false)
const settingsOpen = ref(false)
const columnsOpen = ref(false)
/** The field, tab, or group waiting for its deletion to be confirmed. */
const deleting = ref<Field | Section | null>(null)
const deleteOpen = ref(false)
/** Whether the model of the field being deleted has records, which hold its values. */
const deletingValues = ref(false)
/** Set while finding out whether the model has records, before asking. */
const checkingDelete = ref(false)
const conversionOpen = ref(false)
const conversionField = ref<Field | undefined>()
/** Whether the conversion dialog turns translation on or off rather than changing the type. */
const conversionTranslates = ref(false)
const resumedJob = ref<ConversionJob | null>(null)
/** The conversion of a field of this model that has not ended. */
const activeJob = ref<ConversionJob | null>(null)
/** A deletion of this model with its records that has not ended. */
const deletionJob = ref<ModelDeletionJob | null>(null)
const finishingDeletion = ref(false)
const busy = ref(false)
/** The layout being saved, or rearranged from the keyboard; null when the stored one applies. */
const pendingLayout = ref<LayoutItem[] | null>(null)
const tabList = useTemplateRef('tabList')
/** Whether a field or group is being dragged, which opens an empty top level to drops. */
const dragging = ref(false)
let sortables: Sortable[] = []
let dragAnchor: Node | null = null

const model = computed(() => props.model)
/**
 * Content has the Content API's examples; blocks are not served on their
 * own; a form has the tabs its package brings, such as its settings.
 */
const kindTabs = computed(() =>
  props.model.kind === 'block' ? [] : (registries.modelKinds.find(props.model.kind)?.tabs ?? []),
)
const pageTabs = computed(() => [
  { value: 'fields', label: t('panel.models.pageTabs.fields') },
  ...(isContentKind(props.model.kind)
    ? [{ value: 'api', label: t('panel.models.pageTabs.api') }]
    : []),
  ...kindTabs.value.map((tab) => ({ value: tab.value, label: t(tab.label) })),
])
const pageTab = useRouteTab(() => pageTabs.value.map((tab) => tab.value))
const layout = computed(() => pendingLayout.value ?? layoutOf(props.model))
/** Blocks are named as such, though they are built like any model. */
const area = computed(() => areaOf(props.model.kind))
const topItems = computed(() => itemsOf(layout.value, null))
const tabs = computed(() =>
  layout.value.filter(
    (item): item is Section & { id: string } =>
      isSection(item) && item.kind === 'tab' && item.id !== undefined,
  ),
)
/** Every place a field can go: the top level, then each tab and group. */
const places = computed<Place[]>(() => [
  { container: null, label: t('panel.layout.topLevel') },
  ...sectionsOf(layout.value).flatMap((section) =>
    section.id
      ? [
          {
            container: section.id,
            label: t(section.kind === 'tab' ? 'panel.layout.tab' : 'panel.layout.group', {
              name: section.label,
            }),
          },
        ]
      : [],
  ),
])
const jobFieldLabel = computed(() => {
  const job = activeJob.value

  return job
    ? (props.model.fields.find((field) => field.id === job.input.fieldId)?.label ??
        job.input.from.label)
    : ''
})
const bannerText = computed(() => {
  const job = activeJob.value

  if (!job) return ''
  if (job.state === 'checked')
    return t('panel.conversion.bannerChecked', { name: jobFieldLabel.value })

  return t(
    job.state === 'checking' ? 'panel.conversion.bannerChecking' : 'panel.conversion.banner',
    {
      name: jobFieldLabel.value,
      percent: progressPercent(job),
    },
  )
})
const columnsLabel = computed(() =>
  props.model.listColumns
    ? listColumns(props.model)
        .map((field) => field.label)
        .join(', ') ||
      t(
        props.model.kind === 'form'
          ? 'panel.listColumns.form.receivedOnly'
          : 'panel.listColumns.titleOnly',
      )
    : t('panel.listColumns.automaticShort'),
)
const deletingName = computed(() => deleting.value?.label ?? '')
/** What the delete button says: the field, tab, or group being deleted. */
const deletingAction = computed(() => {
  const item = deleting.value

  if (!item || 'type' in item) return t('panel.layout.deleteFieldAction')

  return t(item.kind === 'tab' ? 'panel.layout.deleteTabAction' : 'panel.layout.deleteGroupAction')
})
const titleLabel = computed(
  () =>
    props.model.fields.find((field) => field.id === props.model.titleField)?.label ??
    t('panel.models.defaultTitle'),
)
const previewLabel = computed(
  () =>
    props.model.fields.find((field) => field.id === props.model.previewImageField)?.label ??
    t('panel.models.previewImage.none'),
)
const orderLabel = computed(() => {
  const order = props.model.defaultOrder

  if (!order) return t('panel.models.defaultOrder.defaultShort')
  if (order.by === 'manual') return t('panel.models.defaultOrder.manualShort')

  const direction = order.direction ?? 'asc'

  if (order.by === 'updatedAt' || order.by === 'title') {
    return t(`panel.models.defaultOrder.${order.by}.${direction}`)
  }

  const field = props.model.fields.find((item) => item.id === order.by)

  return t(`panel.models.defaultOrder.field.${direction}`, { name: field?.label ?? order.by })
})

// An arrangement kept on screen belongs to the model it was made for.
watch(
  () => props.model.id,
  () => {
    pendingLayout.value = null
  },
)

/** Finds a conversion of this model left checking, checked, or converting. */
async function loadActiveJob(): Promise<void> {
  activeJob.value = null
  deletionJob.value = null

  if (!session.can('schema.manage')) return

  try {
    const { jobs } = await operation<{ jobs: (ConversionJob | ModelDeletionJob)[] }>('jobs.list', {
      modelId: props.model.id,
    })
    activeJob.value =
      jobs.find((job): job is ConversionJob => job.kind === 'fields.convert' && isActive(job)) ??
      null
    deletionJob.value = unfinishedDeletions(jobs)[0] ?? null
  } catch {
    // Without the list there is no banner; the conversion dialog still refuses a second job.
  }
}

watch(() => props.model.id, loadActiveJob, { immediate: true })

function convertField(field: Field, translate = false): void {
  conversionField.value = field
  conversionTranslates.value = translate
  resumedJob.value = null
  conversionOpen.value = true
}

function resumeConversion(): void {
  conversionField.value = undefined
  conversionTranslates.value = false
  resumedJob.value = activeJob.value
  conversionOpen.value = true
}

function jobChanged(job: ConversionJob): void {
  activeJob.value = isActive(job) ? job : null
}

/** Finishes deleting the model with its records, then goes back to its list. */
async function finishModelDeletion(): Promise<void> {
  const job = deletionJob.value

  if (!job) return

  const kind = props.model.kind
  finishingDeletion.value = true

  try {
    const last = await finishDeletion(job, (seen) => (deletionJob.value = seen))

    if (last.state !== 'done') {
      toasts.show(t('panel.models.deleteWithRecordsFailed'), 'error')

      return
    }

    await schema.load()
    toasts.show(t('panel.toasts.modelDeleted'))
    await router.push({ name: areaOf(kind) })
  } catch {
    toasts.show(t('panel.models.deleteWithRecordsFailed'), 'error')
  } finally {
    finishingDeletion.value = false
  }
}

/**
 * Shows a new layout at once and saves it; resolves to whether the server
 * accepted it. If saving fails, the stored layout returns with a toast. If
 * it saved but the schema could not be read again, the new layout stays on
 * screen and a toast asks for a reload.
 */
async function saveLayout(items: LayoutItem[]): Promise<boolean> {
  pendingLayout.value = items
  busy.value = true

  try {
    await operation('models.update', { id: props.model.id, layout: items })
  } catch (error) {
    pendingLayout.value = null
    busy.value = false
    toasts.show(layoutError(error), 'error')

    return false
  }

  try {
    await schema.load()
    pendingLayout.value = null
  } catch {
    toasts.show(t('panel.toasts.layoutNotRefreshed'), 'error')
  } finally {
    busy.value = false
  }

  return true
}

function editField(field: Field): void {
  editingField.value = field
  fieldSection.value = null
  fieldDialogOpen.value = true
}

function addField(container: string | null): void {
  editingField.value = undefined
  fieldSection.value = container
  fieldDialogOpen.value = true
}

/** Groups and tabs are added less often than fields, so they wait in the header's "⋯" menu. */
const sectionItems = computed<ActionMenuItem<SectionKind>[]>(() => [
  { key: 'group', label: t('panel.layout.addGroup'), icon: Rows3 },
  { key: 'tab', label: t('panel.layout.addTab'), icon: PanelTop },
])

function addSection(kind: SectionKind): void {
  editingSection.value = undefined
  newSectionKind.value = kind
  sectionDialogOpen.value = true
}

function editSection(section: Section): void {
  editingSection.value = section
  sectionDialogOpen.value = true
}

function placesFor(id: string): Place[] {
  const allowed = containersFor(layout.value, id)
  const current = containerOf(layout.value, id)

  return places.value.filter(
    (place) => allowed.includes(place.container) && place.container !== current,
  )
}

function canMove(id: string, offset: -1 | 1): boolean {
  const siblings = siblingsOf(layout.value, id).map(idOf)
  const to = siblings.indexOf(id) + offset

  return siblings.includes(id) && to >= 0 && to < siblings.length
}

/** Gives focus back to an item's menu button, which may have moved. */
async function focusMenu(id: string): Promise<void> {
  await nextTick()
  document.querySelector<HTMLElement>(`[data-item-menu="${id}"]`)?.focus()
}

/** The name of a field, tab, or group, in what is announced. */
function labelOf(id: string): string {
  return (
    props.model.fields.find((field) => field.id === id)?.label ??
    sectionsOf(layout.value).find((section) => section.id === id)?.label ??
    ''
  )
}

/**
 * Reordering from the keyboard on an item's handle: the item moves among its
 * siblings on screen, and the new layout saves once it is dropped.
 */
const keyboardOrder = useKeyboardReorder({
  position: (id) => {
    const siblings = siblingsOf(layout.value, id).map(idOf)
    const index = siblings.indexOf(id)

    return index < 0 ? undefined : { index, count: siblings.length }
  },
  name: labelOf,
  move: (id, index) => {
    pendingLayout.value = moveItem(layout.value, id, containerOf(layout.value, id) ?? null, index)
  },
  drop: async () => {
    if (pendingLayout.value) await saveLayout(pendingLayout.value)
  },
  cancel: () => {
    pendingLayout.value = null
  },
  focus: (id) => {
    root.value?.querySelector<HTMLElement>(`[data-reorder-handle="${CSS.escape(id)}"]`)?.focus()
  },
})
const announcement = keyboardOrder.announcement

/** Keyboard alternative to dragging: one place up or down among its siblings. */
async function move(id: string, name: string, offset: -1 | 1): Promise<void> {
  const siblings = siblingsOf(layout.value, id).map(idOf)
  const to = siblings.indexOf(id) + offset

  if (!canMove(id, offset)) return

  if (await saveLayout(moveItem(layout.value, id, containerOf(layout.value, id) ?? null, to))) {
    announcement.value = t('panel.fields.moved', { name, position: to + 1, total: siblings.length })
  }

  await focusMenu(id)
}

/** Moves an item to the end of another container, from its menu. */
async function moveTo(id: string, name: string, container: string | null): Promise<void> {
  if (await saveLayout(moveItem(layout.value, id, container, Infinity))) {
    const place = places.value.find((item) => item.container === container)?.label ?? ''

    announcement.value = t('panel.fields.movedTo', { name, place })
  }

  await focusMenu(id)
}

/**
 * Asks before deleting a field, tab, or group. For a field, it first finds
 * out whether the model has records; without knowing, it asks as for one
 * that has. The field or section dialog stays open underneath, so
 * cancelling returns to it with its edits.
 */
async function remove(item: Field | Section): Promise<void> {
  deleting.value = item
  deletingValues.value = false

  if ('type' in item && props.model.kind !== 'block') {
    checkingDelete.value = true

    try {
      const { total } = await operation<{ total: number }>('records.list', {
        modelId: props.model.id,
        limit: 1,
      })
      deletingValues.value = total > 0
    } catch {
      deletingValues.value = true
    } finally {
      checkingDelete.value = false
    }
  }

  deleteOpen.value = true
}

/**
 * Deletes the field, or the tab or group, waiting for confirmation: a
 * section's fields move to where it was.
 */
async function confirmDelete(): Promise<void> {
  const item = deleting.value

  if (!item) return

  if (!('type' in item)) {
    if (item.id && (await saveLayout(removeSection(layout.value, item.id)))) {
      deleteOpen.value = false
      sectionDialogOpen.value = false
      toasts.show(t('panel.toasts.sectionDeleted', { name: item.label }))
    }

    return
  }

  busy.value = true

  try {
    await schema.change('fields.delete', { modelId: props.model.id, id: item.id })
    deleteOpen.value = false
    fieldDialogOpen.value = false
    toasts.show(t('panel.toasts.fieldDeleted'))
  } catch {
    toasts.show(t('panel.toasts.fieldDeleteFailed'), 'error')
  } finally {
    busy.value = false
  }
}

provide(layoutBuilderKey, {
  model,
  layout,
  editable: schema.editable,
  busy,
  reorder: keyboardOrder,
  editField,
  addField,
  editSection,
  placesFor,
  canMove,
  move,
  moveTo,
  remove,
})

/**
 * Where a dragged item landed: the container of the list it was dropped in
 * (none for the tabs, which only change order) and its index among that
 * list's items.
 */
function dropped(list: HTMLElement, itemId: string): { container: string | null; index: number } {
  const order = Array.from(list.children).flatMap((child) =>
    child instanceof HTMLElement && child.dataset.itemId ? [child.dataset.itemId] : [],
  )

  return { container: list.dataset.container || null, index: order.indexOf(itemId) }
}

function destroySortables(): void {
  sortables.forEach((sortable) => sortable.destroy())
  sortables = []
}

/** Drag options shared by the lists of fields and groups and by the tabs. */
function sortable(list: HTMLElement, options: Sortable.Options): Sortable {
  return Sortable.create(list, {
    animation: 150,
    forceFallback: true,
    fallbackOnBody: true,
    swapThreshold: 0.65,
    disabled: busy.value,
    ghostClass: 'layout-ghost',
    fallbackClass: 'layout-dragging',
    onStart: ({ item }) => {
      dragAnchor = item.nextSibling
      dragging.value = !item.classList.contains('layout-tab')
    },
    onEnd: ({ item, from, to, oldIndex, newIndex }) => {
      const id = item.dataset.itemId
      const target = id ? dropped(to, id) : null

      dragging.value = false
      // Put the element back where Vue left it: Vue renders the new layout.
      from.insertBefore(item, dragAnchor)

      if (!id || !target || target.index < 0) return
      if (from === to && oldIndex === newIndex) return

      void saveLayout(moveItem(layout.value, id, target.container, target.index))
    },
    ...options,
  })
}

watch(
  [root, tabList, layout, () => schema.editable.value, pageTab],
  ([element, tabsElement, , editable]) => {
    destroySortables()

    if (!element || !editable) return

    sortables = Array.from(element.querySelectorAll<HTMLElement>('ol[data-container]')).map(
      (list) =>
        sortable(list, {
          // Groups go to the top level or into a tab, never into another group.
          group: {
            name: 'layout-items',
            put: (to, _from, dragged) =>
              !(to.el.dataset.kind === 'group' && dragged.classList.contains('layout-group')),
          },
          handle: '.layout-handle',
          draggable: '.field-card, .layout-group',
        }),
    )

    if (tabsElement) {
      sortables.push(
        sortable(tabsElement, {
          group: 'layout-tabs',
          handle: '.layout-tab__handle',
          draggable: '.layout-tab',
        }),
      )
    }
  },
  { flush: 'post' },
)

watch(busy, (saving) => sortables.forEach((sortable) => sortable.option('disabled', saving)))

onBeforeUnmount(destroySortables)
</script>

<template>
  <div class="model-builder">
    <section ref="root" class="model-builder__main">
      <PageColumn beside-panel>
        <PageHeader :title="model.label" docs="models">
          <template #meta>
            {{ t(`panel.kinds.${model.kind}`) }} ·
            {{ t('panel.models.fieldCount', model.fields.length) }} ·
            <code>{{ model.apiKey }}</code>
          </template>
          <template v-if="schema.editable.value && pageTab === 'fields'" #actions>
            <AppButton @click="addField(null)">
              <AppIcon :icon="Plus" />
              {{ t('panel.fields.add') }}
            </AppButton>
            <ActionMenu
              :label="t('panel.layout.menu')"
              :items="sectionItems"
              @select="addSection"
            />
          </template>
        </PageHeader>

        <p class="visually-hidden" role="status">{{ announcement }}</p>

        <AppTabs
          v-model="pageTab"
          :tabs="pageTabs"
          :label="t('panel.models.pageTabs.label')"
          hide-single-tab
          sticky-on-narrow
          :keep-mounted="kindTabs.length > 0"
        >
          <template #fields>
            <SchemaStateNotice />
            <AppNotice v-if="model.kind === 'block'" :icon="Info">
              {{ t('panel.blocks.notice') }}
            </AppNotice>
            <AppNotice v-if="deletionJob" tone="warning" :icon="RefreshCw">
              {{ t('panel.models.deletionBanner', { percent: progressPercent(deletionJob) }) }}
              <template #actions>
                <AppButton
                  variant="secondary"
                  :busy="finishingDeletion"
                  @click="finishModelDeletion"
                >
                  {{ t('panel.conversion.continue') }}
                </AppButton>
              </template>
            </AppNotice>
            <AppNotice v-if="activeJob" tone="accent" :icon="RefreshCw">
              {{ bannerText }}
              <!-- A conversion under way can always be finished or cancelled,
                   even once changes from outside are pending. -->
              <template v-if="schema.status.value?.editable" #actions>
                <AppButton variant="secondary" @click="resumeConversion">
                  {{
                    activeJob.state === 'checked'
                      ? t('panel.conversion.review')
                      : t('panel.conversion.continue')
                  }}
                </AppButton>
              </template>
            </AppNotice>

            <EmptyState
              v-if="model.fields.length === 0 && tabs.length === 0"
              :icon="TextCursorInput"
              :title="t('panel.fields.empty')"
              :text="t('panel.fields.emptyText')"
            />
            <div
              class="model-builder__layout"
              :class="{ 'model-builder__layout--dragging': dragging }"
              :aria-busy="busy"
            >
              <LayoutList :items="topItems" :container="null" />
              <div v-if="tabs.length > 0" ref="tabList" class="model-builder__tabs">
                <LayoutTab v-for="tab in tabs" :key="tab.id" :tab="tab" />
              </div>
            </div>
          </template>
          <template v-if="isContentKind(model.kind)" #api>
            <ModelApiPanel :model="model" />
          </template>
          <template v-for="tab in kindTabs" :key="tab.value" #[tab.value]>
            <component :is="tab.component" :model="model" />
          </template>
        </AppTabs>
      </PageColumn>
    </section>

    <aside class="model-builder__panel" aria-labelledby="model-panel-title">
      <h2 id="model-panel-title" class="model-builder__panel-title">
        {{ t(`panel.${area}.model`) }}
      </h2>
      <dl class="model-builder__settings">
        <div class="model-builder__setting">
          <dt>{{ t('panel.models.label') }}</dt>
          <dd>{{ model.label }}</dd>
        </div>
        <div class="model-builder__setting">
          <dt>{{ t('panel.models.apiKey') }}</dt>
          <dd>
            <code>{{ model.apiKey }}</code>
          </dd>
        </div>
        <div class="model-builder__setting">
          <dt>{{ t('panel.models.kind') }}</dt>
          <dd>{{ t(`panel.kinds.${model.kind}`) }}</dd>
        </div>
        <div v-if="isContentKind(model.kind)" class="model-builder__setting">
          <dt>{{ t('panel.models.publicRead') }}</dt>
          <dd>{{ model.publicRead ? t('panel.common.yes') : t('panel.common.no') }}</dd>
        </div>
        <div v-if="isContentKind(model.kind)" class="model-builder__setting">
          <dt>{{ t('panel.models.publishOnSaveShort') }}</dt>
          <dd>{{ model.publishOnSave ? t('panel.common.yes') : t('panel.common.no') }}</dd>
        </div>
        <div
          v-if="isContentKind(model.kind) && schema.localeCodes.value.length > 1"
          class="model-builder__setting"
        >
          <dt>{{ t('panel.models.newRecordLocales.short') }}</dt>
          <dd>{{ t(`panel.models.newRecordLocales.${model.newRecordLocales ?? 'all'}`) }}</dd>
        </div>
        <div v-if="isContentKind(model.kind)" class="model-builder__setting">
          <dt>{{ t('panel.models.incompleteDraftsShort') }}</dt>
          <dd>{{ model.incompleteDrafts ? t('panel.common.yes') : t('panel.common.no') }}</dd>
        </div>
        <div
          v-if="isContentKind(model.kind) && schema.localeCodes.value.length > 1"
          class="model-builder__setting"
        >
          <dt>{{ t('panel.models.allLocalesRequiredShort') }}</dt>
          <dd>{{ model.allLocalesRequired ? t('panel.common.yes') : t('panel.common.no') }}</dd>
        </div>
        <div v-if="isContentKind(model.kind)" class="model-builder__setting">
          <dt>{{ t('panel.models.personalDataShort') }}</dt>
          <dd>{{ model.personalData ? t('panel.common.yes') : t('panel.common.no') }}</dd>
        </div>
        <div v-if="model.kind !== 'block'" class="model-builder__setting">
          <dt>{{ t('panel.models.titleField') }}</dt>
          <dd>{{ titleLabel }}</dd>
        </div>
        <div v-if="isContentKind(model.kind)" class="model-builder__setting">
          <dt>{{ t('panel.models.previewImage.short') }}</dt>
          <dd>{{ previewLabel }}</dd>
        </div>
        <div v-if="model.kind === 'collection'" class="model-builder__setting">
          <dt>{{ t('panel.models.defaultOrder.short') }}</dt>
          <dd>
            <AppTooltip :text="orderLabel">
              <span class="model-builder__value">{{ orderLabel }}</span>
            </AppTooltip>
          </dd>
        </div>
        <div class="model-builder__setting">
          <dt>{{ t('panel.models.fields') }}</dt>
          <dd>{{ model.fields.length }}</dd>
        </div>
        <div v-if="model.kind === 'collection'" class="model-builder__setting">
          <dt>{{ t('panel.listColumns.label') }}</dt>
          <dd>
            <AppTooltip :text="columnsLabel">
              <span class="model-builder__value">{{ columnsLabel }}</span>
            </AppTooltip>
          </dd>
        </div>
      </dl>
      <p v-if="model.description" class="model-builder__description">{{ model.description }}</p>
      <AppButton
        v-if="schema.editable.value"
        variant="secondary"
        block
        @click="settingsOpen = true"
      >
        <AppIcon :icon="Settings2" />
        {{ t(`panel.${area}.edit`) }}
      </AppButton>
      <AppButton
        v-if="schema.editable.value && model.kind === 'collection'"
        variant="secondary"
        block
        @click="columnsOpen = true"
      >
        <AppIcon :icon="Columns3" />
        {{ t('panel.listColumns.title') }}
      </AppButton>
    </aside>

    <FieldDialog
      v-model:open="fieldDialogOpen"
      :model="model"
      :field="editingField"
      :section="fieldSection"
      :delete-busy="checkingDelete"
      @convert="convertField"
      @translate="convertField($event, true)"
      @delete="remove"
    />
    <ConversionDialog
      v-model:open="conversionOpen"
      :model="model"
      :field="conversionField"
      :job="resumedJob"
      :translate="conversionTranslates"
      @job="jobChanged"
    />
    <SectionDialog
      v-model:open="sectionDialogOpen"
      :model="model"
      :layout="layout"
      :kind="newSectionKind"
      :section="editingSection"
      @delete="remove"
    />
    <ModelDialog v-model:open="settingsOpen" :model="model" />
    <ListColumnsDialog v-model:open="columnsOpen" :model="model" scope="model" />
    <ConfirmDialog
      v-model:open="deleteOpen"
      :title="t('panel.confirm.deleteTitle', { name: deletingName })"
      :action="deletingAction"
      :type-to-confirm="deleting && 'type' in deleting && deletingValues ? deletingName : undefined"
      :busy="busy"
      @confirm="confirmDelete"
    >
      <template v-if="deleting && 'type' in deleting">
        <p>{{ t('panel.layout.deleteField') }}</p>
        <p v-if="deletingValues">{{ t('panel.layout.deleteFieldValues') }}</p>
        <p>{{ t('panel.confirm.permanent') }}</p>
      </template>
      <p v-else>{{ t('panel.layout.deleteHint') }}</p>
    </ConfirmDialog>
  </div>
</template>

<style lang="scss" scoped>
.model-builder {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 18.75rem;
  min-height: 100%;

  &__main {
    min-width: 0;
    padding-bottom: var(--space-xl);
  }

  // The tab's panel spaces its notices, the empty note, and the layout.
  &__layout {
    display: grid;
    gap: var(--space-l);
  }

  // An empty top level takes no room, except while something can be dropped there.
  &__layout > :deep(.layout-list:empty) {
    display: none;
  }

  &__layout--dragging > :deep(.layout-list:empty) {
    display: grid;
    border: 1px dashed var(--color-border-strong);
    border-radius: 9px;
  }

  &__tabs {
    display: grid;
    gap: var(--space-l);
  }

  &__panel {
    display: flex;
    flex-direction: column;
    gap: var(--space-m);
    padding: 1.25rem;
    border-left: 1px solid var(--color-border);
  }

  &__panel-title {
    margin: 0;
    font-size: var(--text-xs);
    font-weight: 600;
    letter-spacing: 0;
    color: var(--color-faint);
  }

  &__settings {
    margin: calc(var(--space-xs) * -1) 0 0;
  }

  &__setting {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    justify-content: space-between;
    padding: var(--space-xs) 0;
    font-size: var(--text-s);
    border-bottom: 1px solid var(--color-border);

    dt {
      color: var(--color-faint);
    }

    dd {
      min-width: 0;
      margin: 0;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
    }
  }

  &__value {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__description {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }
}

@media (width < 64rem) {
  .model-builder {
    grid-template-columns: minmax(0, 1fr);

    &__panel {
      border-top: 1px solid var(--color-border);
      border-left: 0;
    }
  }
}
</style>
