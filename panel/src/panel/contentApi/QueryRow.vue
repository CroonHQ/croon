<script setup lang="ts">
import { ChevronDown } from '@lucide/vue'
import {
  type FocusOutsideEvent,
  PopoverContent,
  PopoverPortal,
  PopoverRoot,
  PopoverTrigger,
} from 'reka-ui'
import { ref, useTemplateRef } from 'vue'
import AppIcon from '../../shared/components/AppIcon.vue'

/**
 * One part of a query as a cell, its name over what is chosen, that drops
 * its controls down from it without moving anything else. Opening another
 * one, pressing outside, or Escape closes it.
 */
defineProps<{
  label: string
  /** What is chosen, in words. */
  value: string
  /** Whether it takes two columns where there is room, for a value that grows long. */
  wide?: boolean
}>()

const emit = defineEmits<{
  /** It opened or closed. */
  toggle: []
}>()

defineSlots<{ default(): unknown }>()

const trigger = useTemplateRef('trigger')
const align = ref<'start' | 'end'>('start')

/** In the right half of the query, the controls line up with the cell's right edge, to stay within it. */
function onToggle(open: boolean): void {
  const cell = trigger.value
  const query = cell?.parentElement

  if (open && cell && query) {
    const bounds = query.getBoundingClientRect()
    const { left, right } = cell.getBoundingClientRect()
    align.value = (left + right) / 2 > (bounds.left + bounds.right) / 2 + 1 ? 'end' : 'start'
  }

  emit('toggle')
}

/** A list opens on what is chosen in it, rather than on its first option. */
function focusChosen(event: Event): void {
  const chosen = (event.target as HTMLElement).querySelector<HTMLElement>('[type="radio"]:checked')

  if (chosen) {
    event.preventDefault()
    chosen.focus()
  }
}

/** Tab past the last control goes back to the cell: after the controls there is only the end of the page. */
function returnFocus(event: FocusOutsideEvent): void {
  const next = event.detail.originalEvent.target as HTMLElement

  if (next.hasAttribute('data-reka-focus-guard')) trigger.value?.focus()
}
</script>

<template>
  <PopoverRoot @update:open="onToggle">
    <PopoverTrigger as-child>
      <button ref="trigger" class="query-row" :class="{ 'query-row--wide': wide }" type="button">
        <span class="query-row__label">{{ label }}</span>
        <span class="query-row__value">{{ value }}</span>
        <AppIcon class="query-row__chevron" :icon="ChevronDown" :size="14" />
      </button>
    </PopoverTrigger>
    <PopoverPortal>
      <PopoverContent
        class="query-row__content"
        :align="align"
        :side-offset="7"
        :collision-padding="16"
        @open-auto-focus="focusChosen"
        @focus-outside="returnFocus"
      >
        <slot />
      </PopoverContent>
    </PopoverPortal>
  </PopoverRoot>
</template>

<style lang="scss" scoped>
.query-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: var(--space-2xs) var(--space-xs);
  align-items: center;
  min-width: 0;
  padding: var(--space-s) var(--space-m);
  font: inherit;
  font-size: var(--text-s);
  color: var(--color-text);
  text-align: left;
  background: none;
  border: 0;
  box-shadow: 0 0 0 1px var(--color-border);
  cursor: pointer;

  // With two columns, it would leave a gap beside the one before it.
  &--wide {
    @container (width >= 33rem) {
      grid-column: span 2;
    }
  }

  &:hover,
  &[data-state='open'] {
    background: var(--color-hover);
  }

  &:focus-visible {
    outline: 2px solid var(--color-accent);
    outline-offset: -2px;
  }

  &[data-state='open'] &__chevron {
    transform: rotate(180deg);
  }

  &__label {
    grid-column: 1 / -1;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }

  &__value {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__chevron {
    color: var(--color-faint);
    transition: transform 0.15s;
  }
}

@media (prefers-reduced-motion: reduce) {
  .query-row__chevron {
    transition: none;
  }
}
</style>

<!-- Not scoped: the controls render in a portal at the end of <body>. -->
<style lang="scss">
.query-row__content {
  z-index: 60;
  display: grid;
  gap: var(--space-xs);
  // As wide as its controls ask, from its cell's width up to a limit that a wider cell passes.
  width: max-content;
  min-width: var(--reka-popover-trigger-width);
  max-width: min(16rem, var(--reka-popover-content-available-width));
  max-height: min(24rem, var(--reka-popover-content-available-height));
  padding: var(--space-s);
  overflow-y: auto;
  background: var(--color-surface-raised);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-m);
  outline: none;
  box-shadow: var(--shadow-overlay);

  // On a phone, as wide as the page between its margins, whichever cell it drops from.
  @media (width < 40rem) {
    width: calc(100vw - 2 * var(--space-m));
    max-width: none;
  }
}
</style>
