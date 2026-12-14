<script setup lang="ts">
import { File, FileText, Film, Image, Music } from '@lucide/vue'
import { computed } from 'vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import { fileExtension, mediaUrl, previewSrcset } from '../media/assets'
import type { Asset, AssetKind } from '../media/types'

/**
 * An asset's picture: a derived size of an image, framed around its focal
 * point and chosen by the browser for the space it takes (`sizes`), or the
 * icon of its kind, with the extension of a file of no known type.
 * Decorative: the name beside it says what it is.
 */
const props = withDefaults(
  defineProps<{
    asset: Asset
    /** How wide it is drawn, for the browser to choose a size. */
    sizes?: string
    /** `contain` shows the whole image, as a preview; `cover` fills a tile. */
    fit?: 'cover' | 'contain'
  }>(),
  { sizes: '10rem', fit: 'cover' },
)

const KIND_ICONS: Record<AssetKind, typeof Image> = {
  image: Image,
  video: Film,
  audio: Music,
  document: FileText,
  file: File,
}

const source = computed(() => (props.asset.thumbnail ? mediaUrl(props.asset.thumbnail) : null))
const srcset = computed(() => previewSrcset(props.asset) ?? undefined)
const extension = computed(() =>
  props.asset.kind === 'file' ? fileExtension(props.asset.file) : '',
)
const position = computed(() => {
  const point = props.asset.focalPoint

  return point ? `${point.x * 100}% ${point.y * 100}%` : 'center'
})
</script>

<template>
  <span
    class="asset-thumbnail"
    :class="[`asset-thumbnail--${fit}`, { 'asset-thumbnail--picture': source }]"
  >
    <img
      v-if="source"
      class="asset-thumbnail__image"
      :src="source"
      :srcset="srcset"
      :sizes="sizes"
      :style="{ objectPosition: position }"
      alt=""
      loading="lazy"
      decoding="async"
    />
    <span v-else class="asset-thumbnail__type" aria-hidden="true">
      <AppIcon :icon="KIND_ICONS[asset.kind]" :size="22" />
      <span v-if="extension" class="asset-thumbnail__extension">{{ extension }}</span>
    </span>
  </span>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.asset-thumbnail {
  display: grid;
  place-items: center;
  overflow: hidden;
  color: var(--color-muted);
  background: var(--color-surface);

  // A block, so the image's 100 % height fills the box its user sizes (a
  // tile's aspect ratio, a card's square) and covers it; a grid's auto row
  // would size to the image instead. Only the icon is centred in a grid.
  &--picture {
    @include checkerboard;

    display: block;
  }

  &__image {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
  }

  &__type {
    display: grid;
    gap: var(--space-2xs);
    justify-items: center;
    max-width: 100%;
  }

  &__extension {
    max-width: 100%;
    overflow: hidden;
    font-size: var(--text-hint);
    font-weight: 600;
    text-overflow: ellipsis;
    text-transform: uppercase;
  }

  &--contain &__image {
    object-fit: contain;
  }
}
</style>
