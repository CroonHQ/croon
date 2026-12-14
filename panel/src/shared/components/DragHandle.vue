<script setup lang="ts">
import { GripVertical } from '@lucide/vue'
import { useI18n } from 'vue-i18n'
import AppIcon from './AppIcon.vue'
import AppTooltip from './AppTooltip.vue'

/**
 * The handle that reorders an item: drag it with the pointer, or focus it and
 * press Space or Enter to pick the item up, the arrow keys to move it, Space
 * or Enter to drop it, and Escape to put it back (`shared/reorder.ts`). It
 * carries the item's key as `data-reorder-handle`, so the list can find it
 * again after a move. Attributes such as `class` and the key listeners go
 * to the button, not to the tooltip around it.
 */
defineOptions({ inheritAttrs: false })

withDefaults(
  defineProps<{
    /** The item's key among its siblings. */
    item: string
    /** The item's name, to label the handle. */
    name: string
    /** Whether the item is picked up from the keyboard. */
    picked?: boolean
    /** Replaces the default hint shown on hover. */
    title?: string
  }>(),
  { picked: false, title: undefined },
)

const { t } = useI18n()
</script>

<template>
  <AppTooltip v-slot="{ id }" :text="title ?? t('panel.reorder.hint')" align="start">
    <button
      v-bind="$attrs"
      type="button"
      class="drag-handle"
      :class="{ 'drag-handle--picked': picked }"
      :data-reorder-handle="item"
      :aria-label="t('panel.reorder.handle', { name })"
      :aria-describedby="id"
      :aria-pressed="picked"
    >
      <AppIcon :icon="GripVertical" />
    </button>
  </AppTooltip>
</template>

<style lang="scss" scoped>
.drag-handle {
  display: grid;
  flex: none;
  place-items: center;
  width: 1.375rem;
  height: 1.75rem;
  padding: 0;
  color: var(--color-faint);
  background: none;
  border: 0;
  border-radius: 5px;
  cursor: grab;
  touch-action: none;

  &:hover {
    color: var(--color-text);
    background: var(--color-hover);
  }

  &--picked {
    color: var(--color-accent);
    background: var(--color-accent-soft);
  }

  &:focus-visible {
    outline: 2px solid var(--color-accent);
    outline-offset: 0;
  }
}
</style>
