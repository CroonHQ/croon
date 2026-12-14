<script setup lang="ts">
import { Check, Copy } from '@lucide/vue'
import { ref, useTemplateRef } from 'vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'

/**
 * A one-time link shown once, such as an invitation, with a button that
 * copies it. Nothing is sent: the person who made it passes it on however
 * they like. The text says what the link does and until when; the link is
 * selectable, for browsers without clipboard access (plain HTTP).
 */
defineProps<{
  url: string
  /** What the link does and when it expires. */
  message: string
}>()

const { t } = useI18n()
const copied = ref(false)
const copyFailed = ref(false)
const field = useTemplateRef('field')

async function copy(url: string): Promise<void> {
  try {
    // The Clipboard API exists only on HTTPS; plain HTTP falls back to manual copy.
    if (!('clipboard' in navigator)) throw new Error('Clipboard unavailable')
    await navigator.clipboard.writeText(url)
    copied.value = true
  } catch {
    copyFailed.value = true
    field.value?.select()
  }
}
</script>

<template>
  <div class="once-link">
    <p class="once-link__message">{{ message }}</p>
    <div class="once-link__row">
      <input
        ref="field"
        class="once-link__url"
        :value="url"
        readonly
        :aria-label="t('panel.users.link')"
        @focus="($event.target as HTMLInputElement).select()"
      />
      <AppButton variant="secondary" @click="copy(url)">
        <AppIcon :icon="copied ? Check : Copy" />
        {{ copied ? t('panel.users.copied') : t('panel.users.copy') }}
      </AppButton>
    </div>
    <p v-if="copyFailed" class="once-link__hint" role="status">
      {{ t('panel.users.copyManually') }}
    </p>
    <span class="visually-hidden" role="status">{{ copied ? t('panel.users.copied') : '' }}</span>
  </div>
</template>

<style lang="scss" scoped>
@use '../../styles/controls' as *;

.once-link {
  display: grid;
  gap: var(--space-xs);
  padding: var(--space-s) var(--space-m) var(--space-m);
  background: var(--color-surface);
  border-radius: var(--radius-l);

  &__message {
    margin: 0;
    font-size: var(--text-s);
    font-weight: 500;
  }

  &__row {
    display: flex;
    gap: var(--space-xs);
  }

  &__url {
    @include text-control;

    flex: 1;
    min-width: 0;
  }

  &__hint {
    margin: 0;
    font-size: var(--text-hint);
    color: var(--color-muted);
  }
}
</style>
