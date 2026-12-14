<script setup lang="ts">
import { CircleAlert, Copy, RefreshCw, X } from '@lucide/vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'
import { formatBytes } from '../media/assets'
import type { UploadItem } from '../media/useUploads'

/**
 * The files being uploaded, each with a progress bar, what happens to it,
 * and its choices: Retry a failed file (it continues where it stopped),
 * Remove one, or, for a file the library already has, Use existing or
 * Keep both. Changes are announced politely.
 */
defineProps<{ items: readonly UploadItem[] }>()

const emit = defineEmits<{
  retry: [key: number]
  remove: [key: number]
  useExisting: [key: number]
  keepBoth: [key: number]
}>()
const { t, te, locale } = useI18n()

function percent(item: UploadItem): number {
  return item.total === 0 ? 100 : Math.round((item.received / item.total) * 100)
}

function status(item: UploadItem): string {
  if (item.state === 'failed') {
    const key = `panel.media.uploadErrors.${item.error ?? 'failed'}`

    return te(key) ? t(key) : t('panel.media.uploadErrors.failed')
  }

  if (item.state === 'sending') return t('panel.media.sending', { percent: percent(item) })

  return t(`panel.media.states.${item.state}`)
}
</script>

<template>
  <ul v-if="items.length > 0" class="upload-queue" role="list" :aria-label="t('panel.media.queue')">
    <li
      v-for="item in items"
      :key="item.key"
      class="upload-queue__item"
      :class="`upload-queue__item--${item.state}`"
    >
      <div class="upload-queue__row">
        <span class="upload-queue__name">{{ item.file.name }}</span>
        <span class="upload-queue__size">{{ formatBytes(item.file.size, locale) }}</span>
        <span class="upload-queue__actions">
          <AppTooltip
            v-if="
              item.state === 'failed' &&
              !['too_large', 'empty', 'refused_type', 'extension_not_allowed'].includes(
                item.error ?? '',
              )
            "
            :text="t('panel.media.retry', { name: item.file.name })"
          >
            <AppButton
              variant="ghost"
              size="icon"
              :aria-label="t('panel.media.retry', { name: item.file.name })"
              @click="emit('retry', item.key)"
            >
              <AppIcon :icon="RefreshCw" />
            </AppButton>
          </AppTooltip>
          <AppTooltip
            v-if="item.state !== 'adding'"
            :text="t('panel.media.removeUpload', { name: item.file.name })"
          >
            <AppButton
              variant="ghost"
              size="icon"
              :aria-label="t('panel.media.removeUpload', { name: item.file.name })"
              @click="emit('remove', item.key)"
            >
              <AppIcon :icon="X" />
            </AppButton>
          </AppTooltip>
        </span>
      </div>
      <div
        v-if="item.state === 'sending' || item.state === 'waiting' || item.state === 'adding'"
        class="upload-queue__bar"
        role="progressbar"
        :aria-label="t('panel.media.progress', { name: item.file.name })"
        aria-valuemin="0"
        aria-valuemax="100"
        :aria-valuenow="percent(item)"
      >
        <span class="upload-queue__fill" :style="{ width: `${percent(item)}%` }" />
      </div>
      <p class="upload-queue__status" role="status">
        <AppIcon v-if="item.state === 'failed'" :icon="CircleAlert" :size="14" />
        <AppIcon v-else-if="item.state === 'duplicate'" :icon="Copy" :size="14" />
        {{ status(item) }}
      </p>
      <div v-if="item.state === 'duplicate'" class="upload-queue__choices">
        <AppButton variant="secondary" @click="emit('useExisting', item.key)">
          {{ t('panel.media.useExisting') }}
        </AppButton>
        <AppButton variant="secondary" @click="emit('keepBoth', item.key)">
          {{ t('panel.media.keepBoth') }}
        </AppButton>
      </div>
    </li>
  </ul>
</template>

<style lang="scss" scoped>
.upload-queue {
  display: grid;
  gap: var(--space-xs);
  margin: 0;
  padding: 0;
  list-style: none;

  &__item {
    display: grid;
    gap: 0.375rem;
    padding: var(--space-xs) var(--space-xs) var(--space-xs) var(--space-s);
    background: var(--color-surface-raised);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-m);

    &--failed {
      border-color: color-mix(in srgb, var(--color-danger) 40%, var(--color-border));
    }

    &--duplicate {
      border-color: color-mix(in srgb, var(--color-warning) 45%, var(--color-border));
    }
  }

  &__row {
    display: flex;
    gap: var(--space-s);
    align-items: center;
    min-height: var(--control-height-compact);
    font-size: var(--text-s);
  }

  &__name {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    font-weight: 500;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__size {
    font-size: var(--text-xs);
    color: var(--color-faint);
  }

  &__actions {
    display: flex;
    gap: var(--space-2xs);
  }

  &__bar {
    height: 4px;
    overflow: hidden;
    background: var(--color-neutral-soft);
    border-radius: 2px;
  }

  &__fill {
    display: block;
    height: 100%;
    background: var(--color-accent);
    transition: width 0.2s ease-out;

    @media (prefers-reduced-motion: reduce) {
      transition: none;
    }
  }

  &__status {
    display: flex;
    gap: 0.375rem;
    align-items: center;
    margin: 0;
    font-size: var(--text-xs);
    color: var(--color-muted);
  }

  &__item--failed &__status {
    color: var(--color-danger);
  }

  &__item--duplicate &__status {
    color: var(--color-warning);
  }

  &__choices {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
  }
}
</style>
