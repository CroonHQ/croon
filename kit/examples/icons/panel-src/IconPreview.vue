<script setup lang="ts">
import { computed } from 'vue'
import { iconSource } from './icons'

/**
 * An icon drawn from its markup, as an image: the browser shows an SVG
 * image without running anything in it. Decorative, so its text is the
 * label beside it.
 */
const props = defineProps<{ svg: string; size: number }>()
const source = computed(() => iconSource(props.svg))
</script>

<template>
  <img class="icon-preview" :src="source" :width="size" :height="size" alt="" />
</template>

<style lang="scss" scoped>
.icon-preview {
  display: block;
  flex: none;
  object-fit: contain;
}
</style>
