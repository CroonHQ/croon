<script setup lang="ts">
import { ChevronRight, Info, Plus, SearchX } from '@lucide/vue'
import { computed, onMounted, ref, shallowRef, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppNotice from '../../shared/components/AppNotice.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import EmptyState from '../../shared/components/EmptyState.vue'
import { operation } from '../../shared/api'
import { moveIndex } from '../../shared/reorder'
import { useReorderableList } from '../../shared/useReorderableList'
import ModelDialog from '../components/ModelDialog.vue'
import PageColumn from '../components/PageColumn.vue'
import PageHeader from '../components/PageHeader.vue'
import SchemaStateNotice from '../components/SchemaStateNotice.vue'
import SearchBox from '../components/SearchBox.vue'
import { useSession } from '../auth/session'
import { unfinishedDeletions } from '../schema/modelDeletion'
import { registries } from '../registries'
import {
  AREA_ICONS,
  areaOf,
  builderRoute,
  inArea,
  MODEL_KIND_ICONS,
  requestedKind,
  type ModelKindName,
  type SchemaArea,
} from '../schema/modelKinds'
import {
  findModels,
  MODEL_LIST_SORTS,
  modelListReorderMode,
  sortFromQuery,
  sortModels,
  type ModelListSort,
} from '../schema/modelList'
import { useSchema } from '../schema/useSchema'
import { useToasts } from '../toasts'

/**
 * The models of one area, each opening the builder of its fields: the
 * collections and singletons, the blocks, with a note on the fields that
 * place blocks in records, or, while a package offers them, the forms.
 * They come in the order the schema keeps for the area (`schema.get`); a
 * search above the list finds them by label or API name as the person
 * types, in the browser. Models and blocks also sort by label (A–Z or
 * Z–A, kept in the address as `?sort=az`) without changing the stored
 * order, and, while the schema can change, drag into place by their
 * handles (or move from the keyboard), each drop saved with
 * `models.reorder` and put back if that fails; only while the list shows
 * every item in the stored order, without a search. Forms have no order
 * of their own: they come by API name and are not dragged. An address
 * with `?new` (the sidebar's "Create your first model") opens the
 * new-model dialog once the schema is known to be editable. While the
 * schema files hold changes the database has not applied, a notice links
 * to Schema › Changes.
 */
const props = defineProps<{
  area: SchemaArea
}>()

const { t, locale } = useI18n()
const route = useRoute()
const router = useRouter()
const schema = useSchema()
const toasts = useToasts()
const creating = ref(false)
const session = useSession()
/** Models whose deletion with their records was left halfway: their builder finishes it. */
const deleting = ref<string[]>([])

onMounted(async () => {
  if (!session.can('schema.manage')) return

  try {
    const { jobs } = await operation<{ jobs: { kind: string; subject: string; state: string }[] }>(
      'jobs.list',
    )
    deleting.value = unfinishedDeletions(jobs).map((job) => job.subject)
  } catch {
    // Without the list the models show without the note; their builder still has it.
  }
})

/** The kind the new-model dialog starts as, when the address asked for one. */
const newKind = ref<ModelKindName>()

/** Opens the new-model dialog, starting as `kind` or as the dialog's default. */
function create(kind?: ModelKindName): void {
  newKind.value = kind
  creating.value = true
}

// `?new` opens the dialog, once the status says whether the schema may change,
// and leaves the address, so a reload or Back does not open it again;
// `?new=singleton` (a kind the area creates) opens it with that kind chosen.
watch(
  () => [route.query.new, schema.status.value] as const,
  ([wanted, status]) => {
    if (wanted === undefined || status === null) return

    if (status.editable && status.inSync) create(requestedKind(wanted))
    void router.replace({ query: { ...route.query, new: undefined } })
  },
  { immediate: true },
)
const stored = computed(
  () => schema.schema.value?.models.filter((model) => inArea(model, props.area)) ?? [],
)
/** The action a kind of the area brings to the header, such as Pro's spam protection for forms. */
const listAction = computed(
  () =>
    registries.modelKinds
      .all()
      .find((entry) => areaOf(entry.kind) === props.area && entry.listAction)?.listAction,
)
/** Whether the area keeps an order of its own: forms come by API name. */
const ordered = computed(() => props.area !== 'forms')
/** A model as the shared, read-only schema holds it. */
type ListedModel = (typeof stored.value)[number]

/** The models as listed: the stored order, or the order being saved after a drop. */
const models = shallowRef<ListedModel[]>([])
const query = ref('')
/** The order shown, from the page address; the stored one unless A–Z or Z–A is chosen. */
const sort = computed<ModelListSort>({
  get: () => (ordered.value ? sortFromQuery(route.query.sort) : 'manual'),
  set: (value) => {
    void router.replace({
      query: { ...route.query, sort: value === 'manual' ? undefined : value },
    })
  },
})
const shown = computed(() =>
  sortModels(findModels(models.value, query.value), sort.value, locale.value),
)
const ordering = computed(() =>
  modelListReorderMode({
    editable: schema.editable.value && ordered.value,
    searching: query.value.trim() !== '',
    sorted: sort.value !== 'manual',
  }),
)
const draggable = computed(() => ordering.value === 'ready' && models.value.length > 1)

watch(stored, (list) => (models.value = list), { immediate: true })
// Each area starts with its whole list.
watch(
  () => props.area,
  () => (query.value = ''),
)

/** The order before the move being made, to put back if saving it fails. */
let unsaved: ListedModel[] | null = null

const list = useTemplateRef('list')
const reorder = useReorderableList({
  list,
  keys: () => models.value.map((model) => model.id),
  name: (id) => models.value.find((model) => model.id === id)?.label ?? '',
  move: (from, to) => {
    unsaved ??= models.value
    models.value = moveIndex(models.value, from, to)
  },
  drop: () => saveOrder(),
})

/** Saves the order after a drop, unless nothing moved. */
async function saveOrder(): Promise<void> {
  const before = unsaved
  const ids = models.value.map((model) => model.id)

  unsaved = null

  if (!before || before.every((model, index) => model.id === ids[index])) return

  try {
    await schema.change('models.reorder', { ids })
  } catch {
    models.value = before
    toasts.show(t('panel.models.orderFailed'), 'error')
  }
}
</script>

<template>
  <PageColumn class="models">
    <PageHeader
      :title="t(`panel.${area}.title`)"
      :description="t(`panel.${area}.intro`)"
      docs="models"
    >
      <template v-if="schema.editable.value || listAction" #actions>
        <component :is="listAction" v-if="listAction" />
        <AppButton v-if="schema.editable.value" @click="create()">
          <AppIcon :icon="Plus" />
          {{ t(`panel.${area}.create`) }}
        </AppButton>
      </template>
    </PageHeader>

    <div class="models__body">
      <AppNotice v-if="area === 'blocks'" :icon="Info">{{ t('panel.blocks.notice') }}</AppNotice>
      <AppNotice v-if="!schema.editable.value && !schema.outOfSync.value">{{
        t('panel.models.locked')
      }}</AppNotice>
      <SchemaStateNotice />

      <EmptyState
        v-if="schema.schema.value && models.length === 0"
        :icon="AREA_ICONS[area]"
        :title="t(`panel.${area}.empty`)"
        :text="t(`panel.${area}.emptyText`)"
      />
      <template v-else-if="schema.schema.value">
        <div class="models__toolbar">
          <SearchBox v-model="query" class="models__search" :label="t(`panel.${area}.search`)" />
          <label v-if="ordered" class="models__sort">
            <span class="visually-hidden">{{ t('panel.models.sort.label') }}</span>
            <select v-model="sort">
              <option v-for="option in MODEL_LIST_SORTS" :key="option" :value="option">
                {{ t(`panel.models.sort.${option}`) }}
              </option>
            </select>
          </label>
        </div>
        <p v-if="ordering === 'sorted' || ordering === 'searching'" class="models__hint">
          {{ t(`panel.${area}.${ordering}Order`) }}
        </p>
        <EmptyState
          v-if="shown.length === 0"
          :icon="SearchX"
          :title="t(`panel.${area}.noMatches`, { query: query.trim() })"
        >
          <template #action>
            <AppButton variant="secondary" @click="query = ''">
              {{ t('panel.common.clearSearch') }}
            </AppButton>
          </template>
        </EmptyState>
      </template>
      <ul v-if="shown.length > 0" ref="list" class="models__list">
        <li
          v-for="model in shown"
          :key="model.id"
          class="models__entry"
          :class="{ 'models__entry--picked': reorder.picked.value === model.id }"
          data-reorder-item
        >
          <DragHandle
            v-if="draggable"
            :item="model.id"
            :name="model.label"
            :picked="reorder.picked.value === model.id"
            @keydown="reorder.onKeydown($event, model.id)"
            @blur="reorder.onBlur(model.id)"
          />
          <RouterLink class="models__item" :to="builderRoute(model)">
            <span class="models__icon"><AppIcon :icon="MODEL_KIND_ICONS[model.kind]" /></span>
            <span class="models__text">
              <span class="models__name">{{ model.label }}</span>
              <span class="models__meta">
                {{ t(`panel.kinds.${model.kind}`) }} ·
                {{ t('panel.models.fieldCount', model.fields.length) }} ·
                <code>{{ model.apiKey }}</code>
                <template v-if="deleting.includes(model.id)">
                  · <strong class="models__deleting">{{ t('panel.models.beingDeleted') }}</strong>
                </template>
              </span>
            </span>
            <AppIcon class="models__chevron" :icon="ChevronRight" />
          </RouterLink>
        </li>
      </ul>
      <p class="visually-hidden" role="status">{{ reorder.announcement.value }}</p>
    </div>

    <ModelDialog v-model:open="creating" :area="area" :kind="newKind" />
  </PageColumn>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.models {
  &__body {
    display: grid;
    gap: var(--space-m);
    padding-bottom: var(--space-xl);
  }

  &__toolbar {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    align-items: center;
  }

  &__search {
    flex: 0 1 20rem;

    // On a phone the search takes the whole row, and the order goes below.
    @container page (width < 40rem) {
      flex-basis: 100%;
    }
  }

  &__sort select {
    @include text-control;
    @include select-chevron;

    width: auto;
  }

  &__hint {
    margin: 0;
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__list {
    display: grid;
    gap: 0.375rem;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__entry {
    display: flex;
    gap: var(--space-2xs);
    align-items: center;
    border-radius: 9px;

    // Set by SortableJS on the place the dragged model would land.
    &.reorder-ghost {
      opacity: 0.6;
    }

    &--picked .models__item,
    &.reorder-dragging .models__item {
      background: var(--color-accent-soft);
    }
  }

  &__item {
    flex: 1;
    min-width: 0;
    display: flex;
    gap: var(--space-s);
    align-items: center;
    min-height: 3.25rem;
    padding: 0 var(--space-s);
    color: inherit;
    text-decoration: none;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: 9px;

    &:hover {
      border-color: var(--color-border-strong);
    }
  }

  &__icon {
    display: grid;
    flex: none;
    place-items: center;
    width: 1.75rem;
    height: 1.75rem;
    color: var(--color-accent);
    background: var(--color-accent-soft);
    border-radius: var(--radius);
  }

  &__text {
    display: grid;
    flex: 1;
    min-width: 0;
  }

  &__name {
    font-size: 0.84375rem;
    font-weight: 500;
  }

  &__meta {
    overflow: hidden;
    font-size: var(--text-xs);
    color: var(--color-faint);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__deleting {
    font-weight: 600;
    color: var(--color-danger);
  }

  &__chevron {
    color: var(--color-faint);
  }
}
</style>
