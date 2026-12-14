<script setup lang="ts">
import { PanelRightOpen, Plus, Search, X } from '@lucide/vue'
import {
  computed,
  defineAsyncComponent,
  inject,
  nextTick,
  ref,
  shallowRef,
  useTemplateRef,
  watch,
} from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import { BATCH_SIZE, inBatches } from '../../shared/batches'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import StatusBadge from '../../shared/components/StatusBadge.vue'
import { moveIndex } from '../../shared/reorder'
import { useReorderableList } from '../../shared/useReorderableList'
import { previewOf, rememberPreviews } from '../content/recordPreviews'
import { recordTitle } from '../content/recordTitle'
import { recordDrawerKey, relationIds, withLinked, withoutLinked } from '../content/relations'
import type { EditorRecord } from '../content/types'
import { useSession } from '../auth/session'
import type { Asset } from '../media/types'
import { isContentKind, MODEL_KIND_ICONS } from '../schema/modelKinds'
import type { Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import RecordPickerDialog from './RecordPickerDialog.vue'
import RecordPreview from './RecordPreview.vue'

/** The drawer loads when someone creates or opens a record in place; it holds a whole record form. */
const RecordDrawer = defineAsyncComponent(() => import('./RecordDrawer.vue'))

/**
 * Linked records, as cards: the record's preview image when its model has
 * one (else the model's icon), the record's title and model, its status,
 * Open and Remove. Open edits the record in a drawer beside this form,
 * which keeps its unsaved edits; the card shows the record as saved there,
 * and a record deleted since can be removed from there. With `multiple`,
 * the records keep an order, changed by dragging a card's handle or from
 * the keyboard on it. "Choose existing" searches the records of `models`;
 * "Create new" ("Create in {model}" when there are several) creates one in
 * the drawer and links it. Inside the drawer, cards have no Open and there
 * is no Create new, so drawers never stack. A single link offers both
 * buttons only while empty. Linked records are read by ID, so each card is
 * named however old the record is; one deleted since shows as such until
 * it is removed. Only models the person's role reads are searched, and
 * only those it may create in or edit offer Create new and Open; a linked
 * record of a model they cannot read says so. The `id` names the group of
 * cards and buttons, which `<id>-label` labels (as `FormField` with
 * `group` does). The value is a record ID, or a list of them with
 * `multiple`.
 */
const props = defineProps<{
  id: string
  describedBy?: string
  /** The name of what is linked, in the accessible name of the cards and the picker's title. */
  label: string
  /** The IDs of the models whose records may be linked. */
  models: readonly string[]
  /** Several records in an order (a list of IDs), instead of one (an ID). */
  multiple?: boolean
}>()

const model = defineModel<unknown>({ required: true })

const { t } = useI18n()
const schema = useSchema()
const session = useSession()
const drawers = inject(recordDrawerKey, true)

const ids = computed(() => relationIds(model.value))
/**
 * The models it links to that the person may read: only those are
 * searched and shown, and only content (a form's submissions never are).
 */
const readableModels = computed(() =>
  props.models.flatMap((modelId) => {
    const target = schema.modelById(modelId)

    return target && isContentKind(target.kind) && session.canContent(target.id, 'read')
      ? [target]
      : []
  }),
)
/** Whether some linked records may be in models the person may not read. */
const hidesModels = computed(() =>
  props.models.some((modelId) => !session.canContent(modelId, 'read')),
)
/** The models the person may create a record in from here. */
const creatable = computed(() =>
  readableModels.value.filter((target) => session.canContent(target.id, 'create')),
)
const primaryLocale = computed(() => schema.localeCodes.value[0] ?? 'en')

/** Linked records read so far, by ID; null for an ID whose record no longer exists. */
const known = shallowRef(new Map<string, EditorRecord | null>())
const failed = ref(false)
const loading = computed(() => ids.value.some((id) => !known.value.has(id)) && !failed.value)
const picking = ref(false)
/** The record in the drawer: a new one of `model`, or the linked one `recordId`. */
const drawer = ref<{ model: Model; recordId?: string } | null>(null)
const drawerOpen = computed({
  get: () => drawer.value !== null,
  set: (open) => {
    if (!open) drawer.value = null
  },
})

const cards = computed(() =>
  ids.value.map((id) => {
    const record = known.value.get(id) ?? null
    const target = record ? schema.modelByApiKey(record.model) : undefined

    return {
      id,
      record,
      model: target,
      title: record
        ? (target && recordTitle(record, target, primaryLocale.value)) ||
          t('panel.records.untitled')
        : hidesModels.value
          ? t('panel.relations.hidden')
          : t('panel.relations.missing'),
    }
  }),
)
const canChoose = computed(() => props.multiple || ids.value.length === 0)

/**
 * Reads the linked records not read yet, by ID, from each model allowed, in
 * batches of what one list request takes; the cards keep the value's order.
 */
watch(
  ids,
  async (current) => {
    const unknown = current.filter((id) => !known.value.has(id))

    if (unknown.length === 0) return

    try {
      const lists = (
        await inBatches(unknown, (batch) =>
          Promise.all(
            readableModels.value.map((target) =>
              operation<{ records: EditorRecord[]; previews?: Record<string, Asset | null> }>(
                'records.list',
                { modelId: target.id, ids: batch, limit: BATCH_SIZE },
              ),
            ),
          ),
        )
      ).flat()

      for (const { previews } of lists) rememberPreviews(previews)

      const found = new Map(
        lists.flatMap(({ records }) => records.map((record) => [record.id, record])),
      )
      const next = new Map(known.value)

      for (const id of unknown) next.set(id, found.get(id) ?? null)

      known.value = next
      failed.value = false
    } catch {
      failed.value = true
    }
  },
  { immediate: true },
)

function remember(records: readonly EditorRecord[]): void {
  const next = new Map(known.value)

  for (const record of records) next.set(record.id, record)

  known.value = next
}

async function focus(id: string): Promise<void> {
  await nextTick()
  document.getElementById(id)?.focus()
}

/**
 * Links records. A single relation's buttons go once it holds one, so focus
 * moves to the new card's Remove button; otherwise it returns to the button
 * that opened the dialog.
 */
function link(records: EditorRecord[]): void {
  remember(records)
  model.value = withLinked(
    model.value,
    records.map((record) => record.id),
    props.multiple,
  )

  const last = records.at(-1)

  if (!props.multiple && last) void focus(`${props.id}-remove-${last.id}`)
}

function remove(id: string): void {
  const index = ids.value.indexOf(id)
  const remaining = ids.value.filter((item) => item !== id)

  model.value = withoutLinked(model.value, id, props.multiple)
  // Focus moves to the card that took its place, or to the buttons below.
  const next = remaining[Math.min(index, remaining.length - 1)]

  void focus(next === undefined ? `${props.id}-choose` : `${props.id}-remove-${next}`)
}

/** Opens a linked record in the drawer, to edit it in place. */
function edit(id: string, target: Model | undefined): void {
  if (target) drawer.value = { model: target, recordId: id }
}

/** A linked record found deleted in the drawer: the drawer closes and it leaves the field. */
function removeMissing(id: string): void {
  drawer.value = null
  remove(id)
}

/** A record the drawer saved: linked once if new, then shown as it changes (published, say). */
function saved(record: EditorRecord): void {
  if (ids.value.includes(record.id)) remember([record])
  else link([record])
}

const list = useTemplateRef('list')
const order = useReorderableList({
  list,
  keys: () => ids.value,
  name: (id) => cards.value.find((card) => card.id === id)?.title ?? id,
  move: (from, to) => {
    model.value = moveIndex(ids.value, from, to)
  },
})
</script>

<template>
  <div
    :id="id"
    class="relation-input"
    role="group"
    :aria-labelledby="`${id}-label`"
    :aria-label="label"
    :aria-describedby="describedBy"
    :aria-busy="loading"
  >
    <ul
      v-if="ids.length > 0"
      ref="list"
      class="relation-input__cards"
      role="list"
      :aria-label="t('panel.relations.linked', { name: label })"
    >
      <li
        v-for="card in cards"
        :key="card.id"
        class="relation-input__card"
        :class="{ 'relation-input__card--picked': order.picked.value === card.id }"
        data-reorder-item
      >
        <DragHandle
          v-if="multiple && ids.length > 1"
          :item="card.id"
          :name="card.title"
          :picked="order.picked.value === card.id"
          @keydown="order.onKeydown($event, card.id)"
          @blur="order.onBlur(card.id)"
        />
        <template v-if="loading && !known.has(card.id)">
          <AppSkeleton class="relation-input__skeleton" width="60%" />
        </template>
        <template v-else>
          <RecordPreview
            v-if="card.model?.previewImageField && card.record"
            :asset="previewOf(card.id)"
            size="1.75rem"
          />
          <span v-else class="relation-input__icon" aria-hidden="true">
            <AppIcon :icon="MODEL_KIND_ICONS[card.model?.kind ?? 'collection']" :size="14" />
          </span>
          <span class="relation-input__text">
            <span
              class="relation-input__title"
              :class="{ 'relation-input__title--missing': !card.record }"
              >{{ card.title }}</span
            >
            <span v-if="card.model" class="relation-input__model">{{ card.model.label }}</span>
          </span>
          <StatusBadge
            v-if="card.record"
            :status="card.record.status"
            :publish-on-save="card.model?.publishOnSave"
            short
          />
          <AppTooltip
            v-if="drawers && card.record && card.model && session.canContent(card.model.id, 'edit')"
            :text="t('panel.relations.open', { name: card.title })"
          >
            <button
              type="button"
              class="relation-input__action"
              :aria-label="t('panel.relations.open', { name: card.title })"
              @click="edit(card.id, card.model)"
            >
              <AppIcon :icon="PanelRightOpen" :size="14" />
            </button>
          </AppTooltip>
        </template>
        <AppTooltip :text="t('panel.relations.remove', { name: card.title })">
          <button
            :id="`${id}-remove-${card.id}`"
            type="button"
            class="relation-input__action"
            :aria-label="t('panel.relations.remove', { name: card.title })"
            @click="remove(card.id)"
          >
            <AppIcon :icon="X" :size="14" />
          </button>
        </AppTooltip>
      </li>
    </ul>
    <p v-else class="relation-input__empty">{{ t('panel.relations.empty') }}</p>
    <p class="visually-hidden" role="status">{{ order.announcement.value }}</p>

    <div v-if="canChoose" class="relation-input__buttons">
      <AppButton
        :id="`${id}-choose`"
        variant="secondary"
        :disabled="readableModels.length === 0"
        @click="picking = true"
      >
        <AppIcon :icon="Search" />
        {{ t('panel.relations.choose') }}
      </AppButton>
      <template v-if="drawers">
        <AppButton
          v-for="target in creatable"
          :key="target.id"
          variant="ghost"
          @click="drawer = { model: target }"
        >
          <AppIcon :icon="Plus" />
          {{
            readableModels.length === 1
              ? t('panel.relations.createNew')
              : t('panel.relations.createIn', { model: target.label })
          }}
        </AppButton>
      </template>
    </div>
    <p v-if="failed" class="relation-input__error" role="alert">
      {{ t('panel.records.loadFailed') }}
    </p>

    <RecordPickerDialog
      v-model:open="picking"
      :models="readableModels"
      :exclude="ids"
      :multiple="multiple"
      :field-label="label"
      @pick="link"
    />
    <RecordDrawer
      v-if="drawer"
      :key="drawer.recordId ?? drawer.model.id"
      v-model:open="drawerOpen"
      :model="drawer.model"
      :record-id="drawer.recordId"
      @saved="saved"
      @remove="removeMissing"
    />
  </div>
</template>

<style lang="scss" scoped>
.relation-input {
  display: grid;
  gap: var(--space-xs);

  &__cards {
    display: grid;
    gap: var(--space-2xs);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__card {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    min-height: var(--control-height);
    padding: 0.3125rem var(--space-2xs) 0.3125rem var(--space-xs);
    font-size: var(--text-s);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-m);

    &--picked,
    &.reorder-dragging {
      box-shadow:
        0 0 0 1px var(--color-accent),
        var(--shadow-overlay);
    }

    // Set by SortableJS on the place the dragged card would land.
    &.reorder-ghost {
      background: var(--color-accent-soft);
      opacity: 0.6;
    }
  }

  &__skeleton {
    flex: 1;
  }

  &__icon {
    display: grid;
    flex: none;
    place-items: center;
    width: 1.75rem;
    height: 1.75rem;
    color: var(--color-muted);
    background: var(--color-neutral-soft);
    border-radius: var(--radius-s);
  }

  &__text {
    display: grid;
    flex: 1;
    min-width: 0;
    line-height: 1.3;
  }

  &__title {
    overflow: hidden;
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;

    &--missing {
      font-weight: 400;
      font-style: italic;
      color: var(--color-muted);
    }
  }

  &__model {
    font-size: var(--text-xs);
    color: var(--color-faint);
  }

  &__action {
    display: grid;
    flex: none;
    place-items: center;
    width: var(--control-height-compact);
    height: var(--control-height-compact);
    padding: 0;
    color: var(--color-faint);
    background: none;
    border: 0;
    border-radius: var(--radius-s);
    cursor: pointer;

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 0;
    }
  }

  &__empty {
    display: grid;
    place-items: center;
    min-height: var(--control-height);
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-faint);
    border: 1px dashed var(--color-border-strong);
    border-radius: var(--radius-m);
  }

  &__buttons {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
  }

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }
}
</style>
