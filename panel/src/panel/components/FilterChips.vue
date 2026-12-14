<script setup lang="ts">
import { X } from '@lucide/vue'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AppIcon from '../../shared/components/AppIcon.vue'
import AppTooltip from '../../shared/components/AppTooltip.vue'

/** One filter as a chip reads it: "Price" "is between" "10 and 20". */
export interface FilterChip {
  /** Names the filter in `remove`. */
  key: string
  /** What is filtered, such as a field's label; set in bold. */
  label: string
  /** How it is compared, such as "is greater than"; empty for none. */
  condition?: string
  /** The value compared with, as words; set in bold, empty for none. */
  value?: string
}

/**
 * The filters a list applies, as compact chips that each remove one, with
 * Clear all after them. It shows filters, never decides them: the screen
 * turns its filters into chips and applies what `remove` and `clear` ask.
 */
const props = withDefaults(
  defineProps<{
    chips: readonly FilterChip[]
    /** The group's accessible name; "Filters" by default. */
    label?: string
  }>(),
  { label: undefined },
)

const emit = defineEmits<{ remove: [key: string]; clear: [] }>()

const { t } = useI18n()

/** Each chip with its words in one line, for its tooltip and its remove button. */
const shown = computed(() =>
  props.chips.map((chip) => ({
    ...chip,
    text: [chip.label, chip.condition ?? '', chip.value ?? '']
      .filter((part) => part !== '')
      .join(' '),
  })),
)
</script>

<template>
  <div class="filter-chips" role="group" :aria-label="label ?? t('panel.filters.label')">
    <ul class="filter-chips__list">
      <li v-for="chip in shown" :key="chip.key" class="filter-chips__chip">
        <AppTooltip class="filter-chips__tip" :text="chip.text" truncated>
          <span class="filter-chips__text">
            <span class="filter-chips__label">{{ chip.label }}</span>
            {{ chip.condition }}
            <strong v-if="chip.value" class="filter-chips__value">{{ chip.value }}</strong>
          </span>
        </AppTooltip>
        <AppTooltip :text="t('panel.filters.remove', { filter: chip.text })">
          <button
            type="button"
            class="filter-chips__remove"
            :aria-label="t('panel.filters.remove', { filter: chip.text })"
            @click="emit('remove', chip.key)"
          >
            <AppIcon :icon="X" :size="13" />
          </button>
        </AppTooltip>
      </li>
    </ul>
    <button type="button" class="filter-chips__clear" @click="emit('clear')">
      {{ t('panel.filters.clear') }}
    </button>
  </div>
</template>

<style lang="scss" scoped>
.filter-chips {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-xs) var(--space-s);
  align-items: center;

  &__list {
    display: flex;
    flex-wrap: wrap;
    gap: var(--space-xs);
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__chip {
    display: inline-flex;
    gap: var(--space-2xs);
    align-items: center;
    max-width: 100%;
    padding: 0.125rem 0.125rem 0.125rem var(--space-s);
    font-size: var(--text-xs);
    color: var(--color-muted);
    background: var(--color-neutral-soft);
    border: 1px solid var(--color-border);
    border-radius: 999px;
  }

  &__tip {
    min-width: 0;
  }

  &__text {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__label,
  &__value {
    font-weight: 500;
    color: var(--color-text);
  }

  &__remove {
    display: grid;
    flex: none;
    place-items: center;
    width: 1.375rem;
    height: 1.375rem;
    padding: 0;
    color: var(--color-muted);
    cursor: pointer;
    background: none;
    border: 0;
    border-radius: 999px;

    &:hover {
      color: var(--color-text);
      background: var(--color-hover);
    }

    &:focus-visible {
      outline: none;
      box-shadow: var(--focus-ring);
    }
  }

  &__clear {
    padding: 0;
    font: inherit;
    font-size: var(--text-xs);
    color: var(--color-accent);
    cursor: pointer;
    background: none;
    border: 0;

    &:hover {
      text-decoration: underline;
    }

    &:focus-visible {
      border-radius: 4px;
      outline: none;
      box-shadow: var(--focus-ring);
    }
  }
}
</style>
