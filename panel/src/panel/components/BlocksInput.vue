<script setup lang="ts">
import { Plus } from '@lucide/vue'
import { computed, inject, nextTick, ref, useTemplateRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import DragHandle from '../../shared/components/DragHandle.vue'
import { FIELDS } from '../../shared/focus'
import { moveIndex } from '../../shared/reorder'
import { useReorderableList } from '../../shared/useReorderableList'
import {
  blockFormKey,
  blockModelIds,
  blockSummary,
  blocksOf,
  duplicateBlock,
  hasErrorsInside,
  newBlock,
} from '../content/blocks'
import { MODEL_KIND_ICONS } from '../schema/modelKinds'
import type { BlockValue, Field, Model } from '../schema/types'
import { useSchema } from '../schema/useSchema'
import ActionMenu from './ActionMenu.vue'
import BlockCard from './BlockCard.vue'

/**
 * Modular content: the blocks of a field as cards, in order, reordered by
 * dragging their handle (or from the keyboard on it). "Add block" adds one
 * at the end, and the "+" between two cards inserts one there; with
 * several allowed block models, each asks which. A new block opens, with
 * its fields' default values; the others open and close from their
 * header. Duplicate and Delete sit in each card's menu, and deleting asks
 * first. No block can be added past the field's `max`. Errors inside a
 * block are keyed by its place (`sections.0.title`); `path` is the field's.
 * Blocks holding errors open, so their fields show them.
 */
const props = withDefaults(
  defineProps<{
    field: Field
    id: string
    /** The field's error key, such as `sections` or `sections.ca`. */
    path: string
    describedBy?: string
    readonly?: boolean
  }>(),
  { describedBy: undefined, readonly: false },
)

const model = defineModel<unknown>({ required: true })
/** A value inside a block its editor cannot send yet, or null once none is left. */
const emit = defineEmits<{ unreadable: [code: string | null] }>()

const { t } = useI18n()
const schema = useSchema()
const context = inject(blockFormKey, null)

const blocks = computed(() => blocksOf(model.value))
const models = computed(() =>
  blockModelIds(props.field).flatMap((id) => {
    const found = schema.modelById(id)

    return found ? [found] : []
  }),
)
const max = computed(() =>
  typeof props.field.settings.max === 'number' ? props.field.settings.max : Infinity,
)
const canAdd = computed(
  () => !props.readonly && models.value.length > 0 && blocks.value.length < max.value,
)
const menuItems = computed(() =>
  models.value.map((item) => ({ key: item.id, label: item.label, icon: MODEL_KIND_ICONS.block })),
)
/** IDs of the blocks shown open. */
const open = ref(new Set<string>())
/** Blocks holding a value their editor cannot send yet, with its code. */
const unreadable = new Map<string, string>()

// New errors open the blocks that hold them, here and in blocks that open later.
watch(
  () => context?.errors(),
  (errors) => {
    const failing = blocks.value.filter((_, index) =>
      hasErrorsInside(errors ?? {}, `${props.path}.${index}`),
    )

    if (failing.length > 0) open.value = new Set([...open.value, ...failing.map(({ id }) => id)])
  },
  { immediate: true },
)

function setBlocks(next: BlockValue[]): void {
  model.value = next.length > 0 ? next : null
}

function setOpen(id: string, value: boolean): void {
  const next = new Set(open.value)

  if (value) next.add(id)
  else next.delete(id)

  open.value = next
}

function modelOf(block: BlockValue): Model | undefined {
  return schema.modelById(block.type)
}

/** Focuses the first control of a block, or its header when it has none. */
async function focusBlock(id: string): Promise<void> {
  await nextTick()
  const card = document.getElementById(`${props.id}-${id}`)

  ;(card?.querySelector<HTMLElement>(FIELDS) ?? card?.querySelector<HTMLElement>('button'))?.focus()
}

/** Adds a block of `modelId` at `index`, open. */
function add(modelId: string, index: number): void {
  const blockModel = schema.modelById(modelId)

  if (!blockModel || !canAdd.value) return

  const block = newBlock(blockModel)
  const next = [...blocks.value]
  next.splice(index, 0, block)
  setBlocks(next)
  setOpen(block.id, true)
  void focusBlock(block.id)
}

function update(index: number, block: BlockValue): void {
  setBlocks(blocks.value.map((item, i) => (i === index ? block : item)))
}

function duplicate(index: number): void {
  const source = blocks.value[index]

  if (!source || !canAdd.value) return

  const copy = duplicateBlock(source)
  const next = [...blocks.value]
  next.splice(index + 1, 0, copy)
  setBlocks(next)
  setOpen(copy.id, open.value.has(source.id))
  void focusBlock(copy.id)
}

/** Removes a block; focus moves to the card that took its place, or to "Add block". */
function remove(index: number): void {
  const removed = blocks.value[index]
  const next = blocks.value.filter((_, i) => i !== index)

  if (removed) noteUnreadable(removed.id, null)

  setBlocks(next)

  const following = next[Math.min(index, next.length - 1)]

  void nextTick(() =>
    (following
      ? document.querySelector<HTMLElement>(`#${CSS.escape(`${props.id}-${following.id}`)} button`)
      : document.getElementById(`${props.id}-add`)
    )?.focus(),
  )
}

function noteUnreadable(id: string, code: string | null): void {
  if (code === null) unreadable.delete(id)
  else unreadable.set(id, code)

  emit('unreadable', unreadable.values().next().value ?? null)
}

function nameOf(block: BlockValue): string {
  return (
    blockSummary(block, modelOf(block)) || modelOf(block)?.label || t('panel.blockEditor.missing')
  )
}

const list = useTemplateRef('list')
const order = useReorderableList({
  list,
  keys: () => blocks.value.map((block) => block.id),
  name: (key) => {
    const block = blocks.value.find((item) => item.id === key)

    return block ? nameOf(block) : key
  },
  move: (from, to) => setBlocks(moveIndex(blocks.value, from, to)),
})
</script>

<template>
  <div
    :id="id"
    class="blocks-input"
    role="group"
    :aria-labelledby="`${id}-label`"
    :aria-describedby="describedBy"
  >
    <ol v-if="blocks.length > 0" ref="list" class="blocks-input__list">
      <li
        v-for="(block, index) in blocks"
        :id="`${id}-${block.id}`"
        :key="block.id"
        class="blocks-input__item"
        :class="{ 'blocks-input__item--picked': order.picked.value === block.id }"
        data-reorder-item
      >
        <BlockCard
          :block="block"
          :open="open.has(block.id)"
          :model="modelOf(block)"
          :path="`${path}.${index}`"
          :id-prefix="`${id}-${block.id}`"
          :readonly="readonly"
          :allowed="models.some((item) => item.id === block.type)"
          @update:block="update(index, $event)"
          @update:open="setOpen(block.id, $event)"
          @duplicate="duplicate(index)"
          @remove="remove(index)"
          @unreadable="noteUnreadable(block.id, $event)"
        >
          <template v-if="!readonly && blocks.length > 1" #handle>
            <DragHandle
              :item="block.id"
              :name="nameOf(block)"
              :picked="order.picked.value === block.id"
              @keydown="order.onKeydown($event, block.id)"
              @blur="order.onBlur(block.id)"
            />
          </template>
        </BlockCard>
        <div v-if="canAdd && index < blocks.length - 1" class="blocks-input__insert">
          <AppTooltip class="blocks-input__insert-tip" :text="t('panel.blockEditor.insertHere')">
            <ActionMenu
              :label="t('panel.blockEditor.insertHere')"
              :items="menuItems"
              @select="add($event, index + 1)"
            >
              <template #trigger>
                <button
                  type="button"
                  class="blocks-input__insert-button"
                  :aria-label="t('panel.blockEditor.insertHere')"
                >
                  <AppIcon :icon="Plus" :size="12" />
                </button>
              </template>
            </ActionMenu>
          </AppTooltip>
        </div>
      </li>
    </ol>
    <p v-else class="blocks-input__empty">{{ t('panel.blockEditor.none') }}</p>
    <p class="visually-hidden" role="status">{{ order.announcement.value }}</p>

    <div v-if="canAdd" class="blocks-input__buttons">
      <AppButton
        v-if="models.length === 1 && models[0]"
        :id="`${id}-add`"
        variant="secondary"
        @click="add(models[0].id, blocks.length)"
      >
        <AppIcon :icon="Plus" />
        {{ t('panel.blockEditor.addOne', { model: models[0].label }) }}
      </AppButton>
      <ActionMenu
        v-else
        :label="t('panel.blockEditor.add')"
        :items="menuItems"
        @select="add($event, blocks.length)"
      >
        <template #trigger>
          <AppButton :id="`${id}-add`" variant="secondary">
            <AppIcon :icon="Plus" />
            {{ t('panel.blockEditor.add') }}
          </AppButton>
        </template>
      </ActionMenu>
    </div>
  </div>
</template>

<style lang="scss" scoped>
.blocks-input {
  // Keeps the "+" between cards (z-index 1) below the sticky tabs of a form.
  isolation: isolate;
  display: grid;
  gap: var(--space-xs);

  &__list {
    display: grid;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__item {
    display: grid;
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

    & + & {
      margin-top: var(--space-xs);
    }
  }

  // The "+" between two cards shows on hover, or when it has focus.
  &__insert {
    display: grid;
    place-items: center;
    height: 0;
    margin-top: var(--space-xs);
    margin-bottom: calc(var(--space-xs) * -1);
    position: relative;
    z-index: 1;
  }

  // Centred on the line between two blocks, so it covers neither.
  &__insert-tip {
    transform: translateY(-50%);
  }

  &__insert-button {
    display: grid;
    place-items: center;
    width: 1.375rem;
    height: 1.375rem;
    padding: 0;
    color: var(--color-muted);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border-strong);
    border-radius: 50%;
    cursor: pointer;
    opacity: 0;
    transition: opacity 0.12s;

    .blocks-input__item:hover &,
    &:focus-visible,
    &[data-state='open'] {
      opacity: 1;
    }

    &:hover {
      color: var(--color-text);
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 1px;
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
}

@media (prefers-reduced-motion: reduce) {
  .blocks-input__insert-button {
    transition: none;
  }
}
</style>
