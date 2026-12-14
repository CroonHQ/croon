<script setup lang="ts">
/**
 * One step of a walkthrough, inside `GuideSteps`: a card with its number,
 * its title, and whatever the step asks for.
 */
defineProps<{ title: string }>()

defineSlots<{ default: () => unknown }>()
</script>

<template>
  <li class="guide-step">
    <h2 class="guide-step__title">{{ title }}</h2>
    <slot />
  </li>
</template>

<style lang="scss" scoped>
.guide-step {
  display: grid;
  gap: var(--space-s);
  min-width: 0;
  padding: 1.25rem;
  background: var(--color-surface-raised);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-l);
  counter-increment: guide-step;

  &__title {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    margin: 0;
    font-size: var(--text-l);
    font-weight: 600;

    &::before {
      display: inline-grid;
      flex: none;
      place-content: center;
      width: 1.5rem;
      height: 1.5rem;
      font-size: var(--text-xs);
      color: var(--color-accent-text);
      background: var(--color-accent-soft);
      border-radius: 50%;
      content: counter(guide-step);
    }
  }
}
</style>
