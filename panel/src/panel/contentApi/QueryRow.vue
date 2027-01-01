<script setup lang="ts">
import { ChevronRight } from '@lucide/vue'
import AppIcon from '../../shared/components/AppIcon.vue'

/**
 * One part of a query as a quiet line, its name and what is chosen, that
 * opens to change it. Opening one closes the others, so the query reads at
 * a glance. A native disclosure, so it works from the keyboard as it is.
 */
defineProps<{
  label: string
  /** What is chosen, in words. */
  value: string
}>()

defineSlots<{ default(): unknown }>()
</script>

<template>
  <details class="query-row" name="query-row">
    <summary class="query-row__summary">
      <span class="query-row__label">{{ label }}</span>
      <span class="query-row__value">{{ value }}</span>
      <AppIcon class="query-row__chevron" :icon="ChevronRight" :size="14" />
    </summary>
    <div class="query-row__body">
      <slot />
    </div>
  </details>
</template>

<style lang="scss" scoped>
.query-row {
  min-width: 0;
  border-bottom: 1px solid var(--color-border);

  &:last-of-type {
    border-bottom: 0;
  }

  &[open] .query-row__chevron {
    transform: rotate(90deg);
  }

  &__summary {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    padding: var(--space-s) 0;
    font-size: var(--text-s);
    list-style: none;
    border-radius: var(--radius);
    cursor: pointer;

    &::-webkit-details-marker {
      display: none;
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }
  }

  &__label {
    flex: none;
    color: var(--color-muted);
  }

  &__value {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-align: right;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__chevron {
    flex: none;
    color: var(--color-faint);
    transition: transform 0.15s;
  }

  &__body {
    display: grid;
    gap: var(--space-xs);
    padding-bottom: var(--space-m);
  }
}

@media (prefers-reduced-motion: reduce) {
  .query-row__chevron {
    transition: none;
  }
}
</style>
