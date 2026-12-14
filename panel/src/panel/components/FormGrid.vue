<script setup lang="ts">
/**
 * Controls in rows that wrap, as the record editor lays out its fields:
 * twelve columns, so each `FormGridItem` takes a quarter, a third, half,
 * two thirds, three quarters, or the whole row. On narrow screens every
 * item takes the whole row.
 */
defineSlots<{ default(): unknown }>()
</script>

<template>
  <div class="form-grid">
    <slot />
  </div>
</template>

<style lang="scss" scoped>
.form-grid {
  display: grid;
  grid-template-columns: repeat(12, minmax(0, 1fr));
  gap: 1.25rem var(--space-m);
}
</style>
