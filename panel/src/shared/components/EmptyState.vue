<script setup lang="ts">
import type { Component } from 'vue'
import AppIcon from './AppIcon.vue'

/**
 * What a screen or a list says when it has nothing to show yet, or nothing
 * matches a search or filters: an icon, a short title, an optional line
 * about it, and an optional action (such as Clear filters), centred in a
 * dashed frame with clear space around it. One component, so every "nothing
 * here" in the panel looks and reads the same. `compact` is for a section
 * of a page rather than the page itself: the same frame, with less room.
 */
defineProps<{
  icon: Component
  title: string
  text?: string
  compact?: boolean
}>()

defineSlots<{
  action?: () => unknown
}>()
</script>

<template>
  <div class="empty-state" :class="{ 'empty-state--compact': compact }">
    <span class="empty-state__icon"><AppIcon :icon="icon" :size="compact ? 16 : 20" /></span>
    <p class="empty-state__title">{{ title }}</p>
    <p v-if="text" class="empty-state__text">{{ text }}</p>
    <div v-if="$slots.action" class="empty-state__action">
      <slot name="action" />
    </div>
  </div>
</template>

<style lang="scss" scoped>
.empty-state {
  display: grid;
  justify-items: center;
  margin-top: var(--space-s);
  padding: var(--space-xl) var(--space-m);
  text-align: center;
  border: 1px dashed var(--color-border-strong);
  border-radius: var(--radius-l);

  &__icon {
    display: grid;
    place-items: center;
    width: 2.5rem;
    height: 2.5rem;
    margin-bottom: var(--space-s);
    color: var(--color-accent);
    background: var(--color-accent-soft);
    border-radius: var(--radius-l);
  }

  &__title {
    max-width: 32rem;
    margin: 0;
    font-size: var(--text-l);
    font-weight: 600;
    overflow-wrap: anywhere;
  }

  &__text {
    max-width: 28rem;
    margin: var(--space-2xs) 0 0;
    font-size: var(--text-s);
    color: var(--color-muted);
  }

  &__action {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    justify-content: center;
    margin-top: var(--space-m);
  }

  &--compact {
    margin-top: var(--space-2xs);
    padding: var(--space-l) var(--space-m);
  }

  &--compact &__icon {
    width: 2rem;
    height: 2rem;
    margin-bottom: var(--space-xs);
  }

  &--compact &__title {
    font-size: var(--text-m);
  }
}
</style>
