<script setup lang="ts">
import { X } from '@lucide/vue'
import { useI18n } from 'vue-i18n'
import AppButton from '../../shared/components/AppButton.vue'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'

/**
 * The bar over a list whose items are ticked: how many are ticked (or how
 * far an action on them has got), the actions in its slot, and a button
 * that clears the selection. The screen keeps what the actions do. An
 * action's name wrapped in `<span class="bulk-bar__name">` hides on narrow
 * screens, leaving its icon, so the bar stays one row.
 */
withDefaults(
  defineProps<{
    /** The bar's accessible name, such as "Selected records". */
    label: string
    /** How many items are ticked. */
    count: number
    /** How far a running action has got; replaces the count while it runs. */
    progress?: { done: number; total: number } | null
    /** Whether an action runs, which keeps the selection from being cleared. */
    busy?: boolean
    /** Said after the count instead of actions, such as why none applies. */
    note?: string
  }>(),
  { progress: null, busy: false, note: '' },
)

const emit = defineEmits<{ clear: [] }>()

const { t } = useI18n()
</script>

<template>
  <div class="bulk-bar" role="group" :aria-label="label">
    <p class="bulk-bar__count" role="status">
      {{
        progress
          ? t('panel.selection.progress', { done: progress.done, total: progress.total })
          : t('panel.selection.count', { n: count }, count)
      }}
    </p>
    <p v-if="note" class="bulk-bar__note">{{ note }}</p>
    <slot />
    <AppTooltip :text="t('panel.selection.clear')">
      <AppButton
        variant="ghost"
        size="icon"
        :disabled="busy"
        :aria-label="t('panel.selection.clear')"
        @click="emit('clear')"
      >
        <AppIcon :icon="X" />
      </AppButton>
    </AppTooltip>
  </div>
</template>

<style lang="scss" scoped>
.bulk-bar {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-xs);
  align-items: center;

  &__count,
  &__note {
    margin: 0;
    font-size: 0.84375rem;
  }

  &__count {
    margin-right: var(--space-xs);
    font-weight: 500;
    color: var(--color-text);
    white-space: nowrap;
  }

  &__note {
    color: var(--color-muted);
  }
}

// On narrow screens each action is its icon; its name stays for screen readers.
@media (width < 40rem) {
  .bulk-bar :deep(.bulk-bar__name) {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(50%);
    white-space: nowrap;
  }
}
</style>
