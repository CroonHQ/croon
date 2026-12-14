<script setup lang="ts">
import { ChevronRight } from '@lucide/vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'

/**
 * A titled box that opens and closes, as a group of fields in the record
 * editor: a native disclosure, so it works from the keyboard and for
 * screen readers as it is. Its title marks when what it holds has an error
 * or unsaved changes, which shows while it is closed.
 */
defineProps<{
  title: string
  /** It holds something with an error. */
  invalid?: boolean
  /** It holds unsaved changes (an error wins). */
  changed?: boolean
}>()

const open = defineModel<boolean>('open', { default: false })

defineSlots<{ default(): unknown }>()

const { t } = useI18n()

function toggled(event: Event): void {
  const shown = (event.target as HTMLDetailsElement).open
  if (shown !== open.value) open.value = shown
}
</script>

<template>
  <details class="collapsible-section" :open="open" @toggle="toggled">
    <summary class="collapsible-section__summary">
      <AppIcon class="collapsible-section__chevron" :icon="ChevronRight" :size="14" />
      {{ title }}
      <template v-if="invalid">
        <span class="collapsible-section__error" aria-hidden="true" />
        <span class="visually-hidden">{{ t('panel.common.hasErrors') }}</span>
      </template>
      <template v-else-if="changed">
        <span class="collapsible-section__changed" aria-hidden="true" />
        <span class="visually-hidden">{{ t('panel.common.hasChanges') }}</span>
      </template>
    </summary>
    <div class="collapsible-section__body">
      <slot />
    </div>
  </details>
</template>

<style lang="scss" scoped>
@use '../../styles/tabs';

.collapsible-section {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-l);

  &[open] .collapsible-section__chevron {
    transform: rotate(90deg);
  }

  &__summary {
    display: flex;
    gap: var(--space-xs);
    align-items: center;
    padding: var(--space-s) var(--space-m);
    font-size: var(--text-s);
    font-weight: 600;
    list-style: none;
    border-radius: var(--radius-l);
    cursor: pointer;

    &::-webkit-details-marker {
      display: none;
    }

    &:hover {
      background: var(--color-hover);
    }

    &:focus-visible {
      outline: 2px solid var(--color-accent);
      outline-offset: -2px;
    }
  }

  &__chevron {
    color: var(--color-faint);
    transition: transform 0.15s;
  }

  &__error {
    @include tabs.tab-error;
  }

  &__changed {
    @include tabs.tab-changed;
  }

  &__body {
    padding: var(--space-xs) var(--space-m) var(--space-m);
  }
}

@media (prefers-reduced-motion: reduce) {
  .collapsible-section__chevron {
    transition: none;
  }
}
</style>
