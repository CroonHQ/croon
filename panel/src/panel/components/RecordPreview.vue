<script setup lang="ts">
import { computed } from 'vue'
import { mediaUrl, previewPath } from '../media/assets'
import type { Asset } from '../media/types'

/**
 * The small square image that stands for a record in lists, pickers, and
 * linked-record cards: a crop of its model's preview image around the
 * focal point, loaded only when it scrolls into view, or a neutral square
 * when the record has none. Decorative: the title beside it names the
 * record.
 */
const props = withDefaults(
  defineProps<{
    asset: Asset | null
    /** Its side, as a CSS length. */
    size?: string
  }>(),
  { size: '2rem' },
)

const source = computed(() => {
  const path = props.asset ? previewPath(props.asset) : null

  return path ? mediaUrl(path) : null
})
const position = computed(() => {
  const point = props.asset?.focalPoint

  return point ? `${point.x * 100}% ${point.y * 100}%` : 'center'
})
</script>

<template>
  <span class="record-preview" :style="{ width: size, height: size }" aria-hidden="true">
    <img
      v-if="source"
      class="record-preview__image"
      :src="source"
      :style="{ objectPosition: position }"
      alt=""
      loading="lazy"
      decoding="async"
    />
  </span>
</template>

<style lang="scss" scoped>
.record-preview {
  display: inline-block;
  flex: none;
  overflow: hidden;
  vertical-align: middle;
  background: var(--color-neutral-soft);
  border-radius: var(--radius-s);

  &__image {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
}
</style>
