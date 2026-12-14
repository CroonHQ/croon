<script setup lang="ts">
import { PanelRightOpen, Search, TriangleAlert, Upload, X } from '@lucide/vue'
import { computed, inject, nextTick, ref, shallowRef, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { operation } from '../../shared/api'
import { BATCH_SIZE, inBatches } from '../../shared/batches'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import AppSkeleton from '../../shared/components/AppSkeleton.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import { moveIndex } from '../../shared/reorder'
import { useReorderableList } from '../../shared/useReorderableList'
import { useSession } from '../auth/session'
import { recordContextKey } from '../content/recordContext'
import { recordDrawerKey, relationIds, withLinked, withoutLinked } from '../content/relations'
import { acceptFor, differsFromRatio, formatBytes } from '../media/assets'
import type { Asset, AssetKind } from '../media/types'
import { registries, type AssetActionProps } from '../registries'
import { useUploads } from '../media/useUploads'
import { useProject } from '../project/useProject'
import { useSchema } from '../schema/useSchema'
import AssetDrawer from './AssetDrawer.vue'
import AssetThumbnail from './AssetThumbnail.vue'
import MediaPickerDialog from './MediaPickerDialog.vue'
import UploadQueue from './UploadQueue.vue'

/**
 * Assets chosen from the media library, as cards: a thumbnail (or the icon
 * of its kind), the name, its size, and a warning when an image has no alt
 * text in the primary language or does not have the suggested proportions.
 * Details opens the asset's drawer, where alt text, title, and focal point
 * are edited (not inside a record drawer, so drawers never stack); Remove
 * takes it out. With `multiple`, the assets keep an order, changed by
 * dragging a card's handle or from the keyboard on it. "Choose from
 * library" opens the library for the accepted `kinds`, without the
 * `refusedTypes` and only with the `extensions`; Upload sends files
 * straight in (people who manage media only), refusing the others before
 * sending. People who manage media also find, on each card, the actions
 * packages add on assets (`registries.assetActions`), in the language the
 * record shows, which save the texts they apply at once. The `id` names
 * the group of cards and buttons, which `<id>-label` labels (as
 * `FormField` with `group` does). The value is an asset ID, or a list of
 * them with `multiple`.
 */
const props = withDefaults(
  defineProps<{
    id: string
    describedBy?: string
    /** The name of what is chosen, in the accessible name of the cards and the picker's title. */
    label: string
    /** The kinds of asset accepted; images when left out. */
    kinds?: readonly AssetKind[]
    /** Several assets in an order (a list of IDs), instead of one (an ID). */
    multiple?: boolean
    /** Media types refused within the kinds, left out of the picker and the chooser. */
    refusedTypes?: readonly string[]
    /** The only extensions accepted; any when empty. */
    extensions?: readonly string[]
    /** Proportions suggested for images, such as `16:9`: a hint, and a warning on images that differ. */
    aspectRatio?: string
  }>(),
  {
    describedBy: undefined,
    kinds: () => ['image'],
    multiple: false,
    refusedTypes: () => [],
    extensions: () => [],
    aspectRatio: undefined,
  },
)

const model = defineModel<unknown>({ required: true })
const { t, locale } = useI18n()
const session = useSession()
const schema = useSchema()
const project = useProject()
const drawers = inject(recordDrawerKey, true)
const record = inject(recordContextKey, null)

const ids = computed(() => relationIds(model.value))
const primaryLocale = computed(() => schema.localeCodes.value[0] ?? 'en')
const canUpload = computed(() => session.can('media.manage'))
const canChoose = computed(() => props.multiple || ids.value.length === 0)
const assetActions = computed(() =>
  session.can('media.manage') ? registries.assetActions.all() : [],
)

/** Assets read so far, by ID; null for an ID whose asset no longer exists. */
const known = shallowRef(new Map<string, Asset | null>())
const failed = ref(false)
const loading = computed(() => ids.value.some((id) => !known.value.has(id)) && !failed.value)
const picking = ref(false)
const details = ref<string | null>(null)
const detailsOpen = computed({
  get: () => details.value !== null,
  set: (open) => {
    if (!open) details.value = null
  },
})
const fileInput = useTemplateRef('fileInput')

const cards = computed(() =>
  ids.value.map((id) => {
    const asset = known.value.get(id) ?? null

    return {
      id,
      asset,
      name: asset ? asset.name : t('panel.media.missing'),
      warnings: asset ? warnings(asset) : [],
    }
  }),
)

function warnings(asset: Asset): string[] {
  const list: string[] = []

  if (asset.kind === 'image' && !asset.alt[primaryLocale.value]) list.push(t('panel.media.noAlt'))
  if (asset.kind === 'image' && differsFromRatio(asset, props.aspectRatio)) {
    list.push(t('panel.media.otherRatio', { ratio: props.aspectRatio }))
  }

  return list
}

/** Reads the assets not read yet, in batches of what one list request takes; cards keep the value's order. */
watch(
  ids,
  async (current) => {
    const unknown = current.filter((id) => !known.value.has(id))

    if (unknown.length === 0) return

    try {
      const batches = await inBatches(unknown, (batch) =>
        operation<{ assets: Asset[] }>('assets.list', { ids: batch, limit: BATCH_SIZE }),
      )
      const found = new Map(
        batches.flatMap(({ assets }) => assets.map((asset) => [asset.id, asset])),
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

function remember(assets: readonly Asset[]): void {
  const next = new Map(known.value)

  for (const asset of assets) next.set(asset.id, asset)

  known.value = next
}

async function focus(id: string): Promise<void> {
  await nextTick()
  document.getElementById(id)?.focus()
}

/** Adds assets; a single field's buttons go once it holds one, so focus moves to its card. */
function add(assets: Asset[]): void {
  remember(assets)
  model.value = withLinked(
    model.value,
    assets.map((asset) => asset.id),
    props.multiple,
  )

  const last = assets.at(-1)

  if (!props.multiple && last) void focus(`${props.id}-remove-${last.id}`)
}

function remove(id: string): void {
  const index = ids.value.indexOf(id)
  const remaining = ids.value.filter((item) => item !== id)

  model.value = withoutLinked(model.value, id, props.multiple)

  const next = remaining[Math.min(index, remaining.length - 1)]

  void focus(next === undefined ? `${props.id}-choose` : `${props.id}-remove-${next}`)
}

const uploads = useUploads({
  maxBytes: project.maxUploadBytes,
  maxImagePixels: project.maxImagePixels,
  refusedTypes: () => props.refusedTypes,
  extensions: () => props.extensions,
  added: (asset) => {
    add([asset])
    uploads.clearDone()
  },
})

function chooseFiles(event: Event): void {
  const input = event.target as HTMLInputElement
  const files = Array.from(input.files ?? [])

  input.value = ''
  void uploads.add(props.multiple ? files : files.slice(0, 1))
}

/**
 * What an action on an asset's card is given: its texts in the language the
 * record shows (the primary one outside a record), which it saves at once.
 */
function assetActionProps(asset: Asset): AssetActionProps {
  const code = record?.locale() ?? primaryLocale.value

  return {
    asset,
    place: 'card',
    locale: code,
    alt: asset.alt[code] ?? '',
    title: asset.title[code] ?? '',
    apply: async (texts) => {
      const { asset: saved } = await operation<{ asset: Asset }>('assets.update', {
        id: asset.id,
        ...(texts.alt === undefined ? {} : { alt: { [code]: texts.alt } }),
        ...(texts.title === undefined ? {} : { title: { [code]: texts.title } }),
      })

      remember([saved])
    },
  }
}

/** An asset changed in its drawer shows as saved; a deleted one leaves the field. */
function updated(asset: Asset): void {
  remember([asset])
}

function deleted(id: string): void {
  remove(id)
}

const list = useTemplateRef('list')
const order = useReorderableList({
  list,
  keys: () => ids.value,
  name: (id) => cards.value.find((card) => card.id === id)?.name ?? id,
  move: (from, to) => {
    model.value = moveIndex(ids.value, from, to)
  },
})
</script>

<template>
  <div
    :id="id"
    class="media-input"
    role="group"
    :aria-labelledby="`${id}-label`"
    :aria-label="label"
    :aria-describedby="describedBy"
    :aria-busy="loading"
  >
    <ul
      v-if="ids.length > 0"
      ref="list"
      class="media-input__cards"
      role="list"
      :aria-label="t('panel.media.chosen', { name: label })"
    >
      <li
        v-for="card in cards"
        :key="card.id"
        class="media-input__card"
        :class="{ 'media-input__card--picked': order.picked.value === card.id }"
        data-reorder-item
      >
        <DragHandle
          v-if="multiple && ids.length > 1"
          :item="card.id"
          :name="card.name"
          :picked="order.picked.value === card.id"
          @keydown="order.onKeydown($event, card.id)"
          @blur="order.onBlur(card.id)"
        />
        <AppSkeleton v-if="loading && !known.has(card.id)" class="media-input__skeleton" />
        <template v-else>
          <AssetThumbnail
            v-if="card.asset"
            class="media-input__thumbnail"
            :asset="card.asset"
            sizes="2.5rem"
          />
          <span class="media-input__text">
            <span class="media-input__name" :class="{ 'media-input__name--missing': !card.asset }">
              {{ card.name }}
            </span>
            <span v-if="card.asset" class="media-input__meta">
              {{
                card.asset.width && card.asset.height
                  ? t('panel.media.dimensions', {
                      width: card.asset.width,
                      height: card.asset.height,
                    })
                  : formatBytes(card.asset.size, locale)
              }}
            </span>
          </span>
          <AppTooltip v-for="warning in card.warnings" :key="warning" :text="warning">
            <span class="media-input__warning" tabindex="0">
              <AppIcon :icon="TriangleAlert" :size="12" />
              <span class="media-input__warning-text">{{ warning }}</span>
            </span>
          </AppTooltip>
          <template v-if="card.asset">
            <component
              :is="action.component"
              v-for="action in assetActions"
              :key="action.name"
              v-bind="assetActionProps(card.asset)"
            />
          </template>
          <AppTooltip
            v-if="drawers && card.asset"
            :text="t('panel.media.editDetails', { name: card.name })"
          >
            <button
              type="button"
              class="media-input__action"
              :aria-label="t('panel.media.editDetails', { name: card.name })"
              @click="details = card.id"
            >
              <AppIcon :icon="PanelRightOpen" :size="14" />
            </button>
          </AppTooltip>
        </template>
        <AppTooltip :text="t('panel.media.remove', { name: card.name })">
          <button
            :id="`${id}-remove-${card.id}`"
            type="button"
            class="media-input__action"
            :aria-label="t('panel.media.remove', { name: card.name })"
            @click="remove(card.id)"
          >
            <AppIcon :icon="X" :size="14" />
          </button>
        </AppTooltip>
      </li>
    </ul>
    <p v-else-if="uploads.items.value.length === 0" class="media-input__empty">
      {{ t(multiple ? 'panel.media.emptyGallery' : 'panel.media.emptyField') }}
    </p>
    <p class="visually-hidden" role="status">{{ order.announcement.value }}</p>

    <UploadQueue
      :items="uploads.items.value"
      @retry="uploads.retry"
      @remove="uploads.remove"
      @use-existing="uploads.useExisting"
      @keep-both="uploads.keepBoth"
    />

    <div v-if="canChoose" class="media-input__buttons">
      <AppButton :id="`${id}-choose`" variant="secondary" @click="picking = true">
        <AppIcon :icon="Search" />
        {{ t('panel.media.choose') }}
      </AppButton>
      <template v-if="canUpload">
        <AppButton variant="ghost" @click="fileInput?.click()">
          <AppIcon :icon="Upload" />
          {{ t('panel.media.uploadHere') }}
        </AppButton>
        <input
          ref="fileInput"
          class="visually-hidden"
          type="file"
          tabindex="-1"
          aria-hidden="true"
          :accept="acceptFor(kinds, refusedTypes, extensions)"
          :multiple="multiple"
          @change="chooseFiles"
        />
      </template>
      <span v-if="aspectRatio" class="media-input__hint">
        {{ t('panel.media.ratioHint', { ratio: aspectRatio }) }}
      </span>
    </div>
    <p v-if="failed" class="media-input__error" role="alert">
      {{ t('panel.media.loadFailed') }}
    </p>

    <MediaPickerDialog
      v-model:open="picking"
      :kinds="kinds"
      :exclude="ids"
      :refused-types="refusedTypes"
      :extensions="extensions"
      :multiple="multiple"
      :label="label"
      @pick="add"
    />
    <AssetDrawer
      v-if="details"
      :key="details"
      v-model:open="detailsOpen"
      :asset-id="details"
      @updated="updated"
      @deleted="deleted"
    />
  </div>
</template>

<style lang="scss" scoped>
.media-input {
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
    padding: var(--space-2xs) var(--space-2xs) var(--space-2xs) var(--space-2xs);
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
    height: 2.5rem;
  }

  &__thumbnail {
    flex: none;
    width: 2.5rem;
    height: 2.5rem;
    border-radius: var(--radius-s);
  }

  &__text {
    display: grid;
    flex: 1;
    min-width: 0;
    line-height: 1.3;
  }

  &__name {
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

  &__meta {
    font-size: var(--text-xs);
    color: var(--color-faint);
  }

  &__warning {
    display: inline-flex;
    flex: none;
    gap: 0.25rem;
    align-items: center;
    padding: 0.125rem 0.375rem;
    font-size: var(--text-2xs);
    color: var(--color-warning);
    white-space: nowrap;
    background: var(--color-warning-soft);
    border-radius: var(--radius-s);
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
    align-items: center;
  }

  &__hint {
    font-size: var(--text-hint);
    color: var(--color-faint);
  }

  &__error {
    margin: 0;
    font-size: var(--text-s);
    color: var(--color-danger);
  }
}

// On narrow screens a warning keeps its icon; its text stays for screen readers and on hover.
@media (width < 40rem) {
  .media-input__warning-text {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(50%);
    white-space: nowrap;
  }
}
</style>
