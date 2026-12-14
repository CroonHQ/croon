<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { focalPointAt, mediaUrl, nudgeFocalPoint, previewSrcset } from '../media/assets'
import type { Asset, FocalPoint } from '../media/types'

/**
 * An image with its focal point, the part crops keep in view: a click on
 * the image moves it there, and the marker is a button that the arrow keys
 * nudge (5 % a step, 1 % with Shift). Without a focal point the marker
 * sits in the centre, as crops do. A small image is scaled up to fill the
 * preview, its proportions kept, so the marker always has room.
 */
const props = defineProps<{
  asset: Asset
  disabled?: boolean
}>()

const point = defineModel<FocalPoint | null>({ required: true })
const { t } = useI18n()

const shown = computed(() => point.value ?? { x: 0.5, y: 0.5 })
const source = computed(() => mediaUrl(props.asset.thumbnail ?? props.asset.url))
const srcset = computed(() => previewSrcset(props.asset, 1280) ?? undefined)
/** The frame's proportions, which size it before the image loads and scale a small one up. */
const ratio = computed(() =>
  props.asset.width && props.asset.height ? props.asset.width / props.asset.height : null,
)
const label = computed(() =>
  t('panel.media.focalPoint', {
    x: Math.round(shown.value.x * 100),
    y: Math.round(shown.value.y * 100),
  }),
)

function place(event: MouseEvent): void {
  if (props.disabled) return

  point.value = focalPointAt(
    (event.currentTarget as HTMLElement).getBoundingClientRect(),
    event.clientX,
    event.clientY,
  )
}

function nudge(event: KeyboardEvent): void {
  const next = props.disabled ? null : nudgeFocalPoint(point.value, event.key, event.shiftKey)

  if (!next) return

  event.preventDefault()
  point.value = next
}
</script>

<template>
  <div class="focal-point" :class="{ 'focal-point--disabled': disabled }">
    <span class="focal-point__frame" :style="ratio ? { '--focal-point-ratio': ratio } : undefined">
      <img
        class="focal-point__image"
        :src="source"
        :srcset="srcset"
        sizes="40rem"
        :alt="asset.alt[Object.keys(asset.alt)[0] ?? ''] ?? ''"
        @click="place"
      />
      <AppTooltip
        v-slot="{ id }"
        class="focal-point__marker-tip"
        :style="{ left: `${shown.x * 100}%`, top: `${shown.y * 100}%` }"
        :text="disabled ? label : t('panel.media.focalPointHint')"
      >
        <button
          type="button"
          class="focal-point__marker"
          :aria-label="label"
          :aria-describedby="disabled ? undefined : id"
          :disabled="disabled"
          @keydown="nudge"
        />
      </AppTooltip>
    </span>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.focal-point {
  @include checkerboard;

  --focal-point-height: 22rem;

  display: grid;
  place-items: center;
  padding: var(--space-s);
  border-radius: var(--radius-l);

  // As wide as the preview allows at most 22 rem high, so the marker sits on
  // the image itself however small the file is.
  &__frame {
    position: relative;
    display: block;
    width: min(100%, var(--focal-point-height) * var(--focal-point-ratio, 1));
    line-height: 0;
  }

  &__image {
    display: block;
    width: 100%;
    height: auto;
    aspect-ratio: var(--focal-point-ratio, auto);
    cursor: crosshair;
    border-radius: var(--radius-s);
  }

  &--disabled &__image {
    cursor: default;
  }

  &__marker-tip {
    position: absolute;
    transform: translate(-50%, -50%);
  }

  &__marker {
    width: 1.5rem;
    height: 1.5rem;
    padding: 0;
    background: color-mix(in srgb, var(--color-accent) 30%, transparent);
    border: 2px solid #fff;
    border-radius: 50%;
    box-shadow:
      0 0 0 1px rgb(0 0 0 / 45%),
      0 1px 4px rgb(0 0 0 / 35%);
    cursor: grab;

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: 2px;
    }

    &:disabled {
      cursor: default;
    }
  }
}
</style>
