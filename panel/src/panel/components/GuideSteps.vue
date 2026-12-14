<script setup lang="ts">
/**
 * The numbered steps of a walkthrough (the site guide, connecting an
 * agent): a list of `GuideStep` cards, which it numbers in order.
 */
defineSlots<{ default: () => unknown }>()
</script>

<template>
  <ol class="guide-steps" role="list">
    <slot />
  </ol>
</template>

<style lang="scss" scoped>
.guide-steps {
  display: grid;
  gap: var(--space-m);
  margin: 0;
  padding: 0;
  list-style: none;
  counter-reset: guide-step;
}
</style>
