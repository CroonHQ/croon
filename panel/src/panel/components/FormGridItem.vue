<script setup lang="ts">
import type { FieldWidth } from '../schema/types'

/**
 * One cell of a `FormGrid`: a control, or a `CollapsibleSection` of them,
 * as wide as a percentage of the row (the whole row on narrow screens).
 */
withDefaults(
  defineProps<{
    /** The share of the row it takes, in percent. */
    width?: FieldWidth
  }>(),
  { width: 100 },
)

defineSlots<{ default(): unknown }>()
</script>

<template>
  <div class="form-grid-item" :class="`form-grid-item--${width}`">
    <slot />
  </div>
</template>

<style lang="scss" scoped>
// Columns of the twelve of `FormGrid` that each width spans.
$spans: (
  25: 3,
  33: 4,
  50: 6,
  66: 8,
  75: 9,
  100: 12,
);

.form-grid-item {
  display: grid;
  grid-column: 1 / -1;
  min-width: 0;

  @each $width, $span in $spans {
    &--#{$width} {
      grid-column: span $span;
    }
  }
}

@media (width < 40rem) {
  .form-grid-item {
    grid-column: 1 / -1;
  }
}
</style>
