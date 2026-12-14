<script setup lang="ts">
/**
 * A shimmering placeholder for text or a control whose data is loading. It is
 * hidden from assistive technology: the region that loads says it is busy.
 */
withDefaults(
  defineProps<{
    width?: string
    height?: string
  }>(),
  { width: '100%', height: '0.75rem' },
)
</script>

<template>
  <span class="app-skeleton" :style="{ width, height }" aria-hidden="true" />
</template>

<style lang="scss" scoped>
.app-skeleton {
  display: block;
  max-width: 100%;
  background: linear-gradient(
    90deg,
    var(--color-neutral-soft),
    var(--color-hover),
    var(--color-neutral-soft)
  );
  background-size: 200% 100%;
  border-radius: var(--radius-s);
  animation: app-skeleton 1.4s linear infinite;
}

@keyframes app-skeleton {
  to {
    background-position: -200% 0;
  }
}
</style>
