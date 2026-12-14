<script setup lang="ts">
import type { Component } from 'vue'

/**
 * A Lucide icon with the panel's line weight. Icons are decorative: the text
 * next to them, or an accessible label on their button, says what they mean.
 */
withDefaults(
  defineProps<{
    icon: Component
    size?: number
  }>(),
  { size: 16 },
)
</script>

<template>
  <component :is="icon" class="app-icon" :size="size" :stroke-width="1.5" aria-hidden="true" />
</template>

<style lang="scss" scoped>
.app-icon {
  flex: none;
}
</style>
