<script setup lang="ts">
import { Check } from '@lucide/vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import { formatBytes } from '../media/assets'
import type { Asset } from '../media/types'
import AssetThumbnail from './AssetThumbnail.vue'

/**
 * Assets as a grid of tiles: the picture, the uploaded name, and the size
 * (pixels for images, bytes for the rest). Tiles open an asset (`open`),
 * pick one at once (`single`), or tick several (`multiple`), each as a
 * native button or checkbox. `manage` tiles open an asset and have a
 * checkbox of their own to select it (`toggle`), and can be dragged onto a
 * folder (`drag`): the list item is what drags, never the button, which
 * some browsers never let start a drag. `disabled` tiles are already in use
 * where they would be picked.
 */
withDefaults(
  defineProps<{
    assets: readonly Asset[]
    mode?: 'open' | 'single' | 'multiple' | 'manage'
    selected?: readonly string[]
    disabled?: readonly string[]
  }>(),
  { mode: 'open', selected: () => [], disabled: () => [] },
)

const emit = defineEmits<{
  open: [asset: Asset]
  toggle: [asset: Asset, checked: boolean]
  drag: [asset: Asset, event: DragEvent]
  dragEnd: []
}>()
const { t, locale } = useI18n()

function meta(asset: Asset): string {
  const size =
    asset.width && asset.height
      ? t('panel.media.dimensions', { width: asset.width, height: asset.height })
      : formatBytes(asset.size, locale.value)

  return asset.sample ? t('panel.media.sampleMeta', { meta: size }) : size
}
</script>

<template>
  <ul class="media-grid" role="list">
    <li
      v-for="asset in assets"
      :key="asset.id"
      class="media-grid__item"
      :draggable="mode === 'manage'"
      @dragstart="mode === 'manage' && emit('drag', asset, $event)"
      @dragend="mode === 'manage' && emit('dragEnd')"
    >
      <label
        v-if="mode === 'multiple'"
        class="media-grid__tile"
        :class="{
          'media-grid__tile--selected': selected.includes(asset.id),
          'media-grid__tile--disabled': disabled.includes(asset.id),
        }"
      >
        <input
          type="checkbox"
          class="media-grid__check"
          :checked="selected.includes(asset.id) || disabled.includes(asset.id)"
          :disabled="disabled.includes(asset.id)"
          @change="emit('toggle', asset, ($event.target as HTMLInputElement).checked)"
        />
        <AssetThumbnail class="media-grid__picture" :asset="asset" sizes="11rem" />
        <span class="media-grid__name">{{ asset.name }}</span>
        <span class="media-grid__meta">{{ meta(asset) }}</span>
      </label>
      <input
        v-if="mode === 'manage'"
        type="checkbox"
        class="media-grid__check media-grid__check--own"
        :checked="selected.includes(asset.id)"
        :aria-label="t('panel.media.select', { name: asset.name })"
        @change="emit('toggle', asset, ($event.target as HTMLInputElement).checked)"
      />
      <button
        v-if="mode !== 'multiple'"
        type="button"
        class="media-grid__tile"
        :disabled="disabled.includes(asset.id)"
        :class="{
          'media-grid__tile--disabled': disabled.includes(asset.id),
          'media-grid__tile--selected': mode === 'manage' && selected.includes(asset.id),
        }"
        @click="mode === 'single' ? emit('toggle', asset, true) : emit('open', asset)"
      >
        <span v-if="disabled.includes(asset.id)" class="media-grid__badge">
          <AppIcon :icon="Check" :size="12" />
          <span class="visually-hidden">{{ t('panel.media.alreadyChosen') }}</span>
        </span>
        <AssetThumbnail class="media-grid__picture" :asset="asset" sizes="11rem" />
        <span class="media-grid__name">{{ asset.name }}</span>
        <span class="media-grid__meta">{{ meta(asset) }}</span>
      </button>
    </li>
  </ul>
</template>

<style lang="scss" scoped>
.media-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr));
  gap: var(--space-s);
  margin: 0;
  padding: 0;
  list-style: none;

  &__item {
    position: relative;
    min-width: 0;
  }

  &__tile {
    position: relative;
    display: grid;
    gap: 0.125rem;
    width: 100%;
    padding: var(--space-2xs) var(--space-2xs) var(--space-xs);
    font: inherit;
    color: inherit;
    text-align: left;
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-l);
    cursor: pointer;

    &:hover {
      border-color: var(--color-border-strong);
      box-shadow: var(--shadow);
    }

    &:focus-visible,
    &:has(:focus-visible) {
      outline: 2px solid var(--color-accent);
      outline-offset: 1px;
    }

    &--selected {
      border-color: var(--color-accent);
      box-shadow: 0 0 0 1px var(--color-accent);
    }

    &--disabled {
      cursor: default;
      opacity: 0.55;
    }
  }

  &__check {
    position: absolute;
    top: var(--space-xs);
    left: var(--space-xs);
    z-index: 1;
    margin: 0;

    &:focus-visible {
      outline: none;
    }

    // Beside the tile's button, not inside it: a control cannot hold another.
    &--own {
      z-index: 2;
      width: 1rem;
      height: 1rem;
      cursor: pointer;

      &:focus-visible {
        outline: 2px solid var(--color-accent);
        outline-offset: 1px;
      }
    }
  }

  &__badge {
    position: absolute;
    top: var(--space-xs);
    left: var(--space-xs);
    z-index: 1;
    display: grid;
    place-items: center;
    width: 1.25rem;
    height: 1.25rem;
    color: var(--color-on-accent);
    background: var(--color-accent);
    border-radius: 50%;
  }

  &__picture {
    aspect-ratio: 4 / 3;
    margin-bottom: var(--space-2xs);
    border-radius: var(--radius);
  }

  &__name {
    overflow: hidden;
    padding: 0 var(--space-2xs);
    font-size: var(--text-s);
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__meta {
    padding: 0 var(--space-2xs);
    font-size: var(--text-xs);
    color: var(--color-faint);
  }
}
</style>
